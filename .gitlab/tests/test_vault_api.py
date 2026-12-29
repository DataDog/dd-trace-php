#!/usr/bin/env python3
"""Exercise the Vault HTTP helper and its callers without real credentials."""

import json
import os
from pathlib import Path
import shlex
import shutil
import subprocess
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


ROOT = Path(__file__).resolve().parents[2]
GITLAB = ROOT / ".gitlab"
API_KEY = "kv/k8s/gitlab-runner/dd-trace-php/datadoghq-api-key"
DOCKER_SECRET = "kv/k8s/gitlab-runner/dd-trace-php/dockerhub"


class VaultHandler(BaseHTTPRequestHandler):
    def do_GET(self):
        self.server.requests.append((self.path, self.headers.get("X-Vault-Request")))
        status = self.server.statuses.pop(0) if self.server.statuses else self.server.status
        self.send_response(status)
        if status == 302:
            self.send_header("Location", "/redirected")
        self.end_headers()
        if status != 200:
            self.wfile.write(b"sensitive error body")
        elif self.path.endswith("/dockerhub"):
            self.wfile.write(json.dumps({"data": {"data": {"user": "test-user", "token": "test-token"}}}).encode())
        else:
            self.wfile.write(json.dumps({"data": {"data": {"key": "test-api-key"}}}).encode())

    def log_message(self, *args):
        pass


class VaultApiTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not shutil.which("jq"):
            raise RuntimeError("jq is required by the Vault caller tests")
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), VaultHandler)
        cls.thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        cls.thread.start()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()
        cls.thread.join()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.dir = Path(self.tmp.name)
        self.bin = self.dir / "bin"
        self.bin.mkdir()
        self.server.status = 200
        self.server.statuses = []
        self.server.requests = []
        self.env = os.environ.copy()
        for name in ("DD_API_KEY", "DATADOG_API_KEY", "DD_DATACENTER", "VAULT_ADDR", "DATADOG_CI_PATH"):
            self.env.pop(name, None)
        self.env.update({
            "PATH": f"{self.bin}{os.pathsep}{self.env['PATH']}",
            "VAULT_ADDR": f"http://127.0.0.1:{self.server.server_port}/",
            "CI_PROJECT_DIR": str(self.dir),
            "GITHUB_RELEASES_MIRROR": "https://example.invalid",
            "NO_PROXY": "127.0.0.1,localhost",
            "no_proxy": "127.0.0.1,localhost",
        })

    def stub(self, name, content):
        path = self.bin / name
        path.write_text("#!/bin/sh\nset -eu\n" + content + "\n")
        path.chmod(0o755)
        return path

    def run_script(self, name, *args):
        return subprocess.run([str(GITLAB / name), *args], env=self.env,
                              text=True, capture_output=True, timeout=20)

    def mock_curl(self, status, code):
        self.env.update(MOCK_HTTP_STATUS=status, MOCK_CURL_STATUS=str(code),
                        MOCK_CURL_ARGS=str(self.dir / "curl-args"))
        self.stub("curl", """
printf '%s\\n' "$@" > "$MOCK_CURL_ARGS"
out=''
while [ "$#" -gt 0 ]; do
  if [ "$1" = --output ]; then out=$2; shift; fi
  shift
done
printf '%s' 'mock response' > "$out"
printf '%s' "$MOCK_HTTP_STATUS"
exit "$MOCK_CURL_STATUS"
""")

    def test_kv_v2_paths_header_and_raw_json(self):
        for path, field, expected in ((API_KEY, "key", "test-api-key"),
                                      (DOCKER_SECRET, "token", "test-token")):
            with self.subTest(path=path):
                result = self.run_script("read-vault-secret.sh", path)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(json.loads(result.stdout)["data"]["data"][field], expected)
                self.assertEqual(self.server.requests[-1], ("/v1/kv/data/" + path[3:], "true"))

    def test_helper_runs_from_prepare_artifacts_without_checkout(self):
        artifact_dir = self.dir / "artifacts-only" / ".gitlab"
        artifact_dir.mkdir(parents=True)
        for name in ("read-vault-secret.sh", "transient-curl-error.sh"):
            shutil.copy2(GITLAB / name, artifact_dir / name)
        result = subprocess.run([str(artifact_dir / "read-vault-secret.sh"), API_KEY],
                                env=self.env, text=True, capture_output=True, timeout=20)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout)["data"]["data"]["key"], "test-api-key")

    def test_http_error_and_redirect_never_expose_body_or_follow_redirect(self):
        for status in (403, 404, 302):
            with self.subTest(status=status):
                self.server.status = status
                result = self.run_script("read-vault-secret.sh", API_KEY)
                self.assertEqual(result.returncode, 1)
                self.assertEqual(result.stdout, "")
                self.assertNotIn("sensitive error body", result.stderr)
        self.assertEqual(len(self.server.requests), 3)

    def test_replication_lag_signals_coverage_retry_but_permission_denial_does_not(self):
        self.stub("sleep", ":")
        (self.dir / "coverage.lcov").write_text("end_of_record\n")
        for status, expected, attempts in ((412, 75, 4), (403, 1, 1)):
            for script, args in (("read-vault-secret.sh", (API_KEY,)),
                                 ("upload-code-coverage-to-datadog.sh", ("coverage.lcov",))):
                with self.subTest(status=status, script=script):
                    self.server.status = status
                    self.server.requests = []
                    result = self.run_script(script, *args)
                    self.assertEqual(result.returncode, expected, result.stderr)
                    self.assertEqual(len(self.server.requests), attempts)
                    self.assertEqual(result.stdout, "")
                    self.assertNotIn("sensitive error body", result.stderr)

    def test_replication_lag_recovers_without_retrying_the_job(self):
        self.stub("sleep", ":")
        self.server.statuses = [412, 412, 200]
        result = self.run_script("read-vault-secret.sh", API_KEY)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(len(self.server.requests), 3)
        self.assertEqual(json.loads(result.stdout)["data"]["data"]["key"], "test-api-key")
        self.assertNotIn("sensitive error body", result.stderr)

    def test_transient_and_permanent_failures(self):
        for status, code, expected in (("503", 22, 75), ("429", 22, 75),
                                        ("403", 22, 1), ("000", 7, 75),
                                        ("000", 60, 1)):
            with self.subTest(status=status, code=code):
                self.mock_curl(status, code)
                result = self.run_script("read-vault-secret.sh", API_KEY)
                self.assertEqual(result.returncode, expected, result.stderr)
                self.assertEqual(result.stdout, "")

    def test_fallback_address_and_missing_or_invalid_inputs(self):
        self.mock_curl("200", 0)
        del self.env["VAULT_ADDR"]
        self.env["DD_DATACENTER"] = "test.example"
        result = self.run_script("read-vault-secret.sh", API_KEY)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("https://vault.test.example/v1/kv/data/", (self.dir / "curl-args").read_text())
        del self.env["DD_DATACENTER"]
        self.assertEqual(self.run_script("read-vault-secret.sh", API_KEY).returncode, 1)
        for path in ("bad/path", "kv/", "kv/../secret", "kv/a?b"):
            self.assertEqual(self.run_script("read-vault-secret.sh", path).returncode, 64)

    def test_docker_login_success_and_best_effort_failure(self):
        self.env["DOCKER_LOGIN_ARGS"] = str(self.dir / "docker-args")
        self.env["DOCKER_LOGIN_STDIN"] = str(self.dir / "docker-stdin")
        self.stub("docker", 'printf "%s\\n" "$@" > "$DOCKER_LOGIN_ARGS"\n'
                            'read -r token\nprintf "%s" "$token" > "$DOCKER_LOGIN_STDIN"')
        result = self.run_script("dockerhub-login.sh")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual((self.dir / "docker-stdin").read_text(), "test-token")
        self.assertIn("test-user", (self.dir / "docker-args").read_text())
        (self.dir / "docker-args").unlink()
        self.server.status = 403
        result = self.run_script("dockerhub-login.sh")
        self.assertEqual(result.returncode, 0)
        self.assertIn("Skipping Docker Hub authentication", result.stderr)
        self.assertFalse((self.dir / "docker-args").exists())

    def test_coverage_success_and_retryable_vault_failure(self):
        self.env["DATADOG_CI_PATH"] = str(self.stub("datadog-ci", 'test "$DD_API_KEY" = test-api-key'))
        self.stub("sed", ":")  # The caller uses GNU sed; the report needs no rewriting here.
        (self.dir / "coverage.lcov").write_text("end_of_record\n")
        result = self.run_script("upload-code-coverage-to-datadog.sh", "coverage.lcov")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.mock_curl("503", 22)
        result = self.run_script("upload-code-coverage-to-datadog.sh", "coverage.lcov")
        self.assertEqual(result.returncode, 75, result.stderr)

    def test_pipeline_tag_strict_and_best_effort_failure(self):
        self.env["HOME"] = str(self.dir)
        self.stub("npx", ":")
        self.stub("npm", ":")
        self.stub("datadog-ci", 'test "$DATADOG_API_KEY" = test-api-key')
        result = self.run_script("tag-pipeline-green-ci-excluded.sh")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.server.status = 403
        result = self.run_script("tag-pipeline-green-ci-excluded.sh")
        self.assertEqual(result.returncode, 0)
        self.assertIn("skipping green_ci.excluded tag", result.stderr)
        self.env["GREEN_CI_EXCLUDE_STRICT"] = "true"
        result = self.run_script("tag-pipeline-green-ci-excluded.sh")
        self.assertEqual(result.returncode, 1)

    def test_junit_success_and_best_effort_failure(self):
        self.stub("sleep", ":")
        self.server.statuses = [412, 200]
        self.stub("apk", ":")
        self.stub("node", "echo v20.0.0")
        self.stub("npx", 'test "$DATADOG_API_KEY" = test-api-key')
        sed = shlex.quote(shutil.which("sed"))
        self.stub("sed", f'if [ "${{1:-}}" = "-i" ]; then exit 0; fi\nexec {sed} "$@"')
        (self.dir / "artifacts").mkdir()
        (self.dir / "artifacts" / "junit.xml").write_text("<testsuite/>\n")
        result = self.run_script("upload-junit-to-datadog.sh")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("JUnit upload completed", result.stdout)
        self.assertEqual(len(self.server.requests), 2)
        self.server.status = 403
        result = self.run_script("upload-junit-to-datadog.sh")
        self.assertEqual(result.returncode, 0)
        self.assertIn("Skipping JUnit upload", result.stderr)


if __name__ == "__main__":
    unittest.main()
