Changelog for older versions can be found in our [release page](https://github.com/DataDog/dd-trace-php/releases).

## Tracer

### Fixed
- Fix intermittent `proc_close()` warnings and `-1` returns with the exec integration on PHP 8.4.29+, 8.5.14+, and 8.6.1+ #4664 (thank you @X-Coder264 and others for reporting #4650!)
- Fix a crash when calling `proc_open()` with an explicit environment array in some tracer-only builds #4533

### Internal
- Normalize Symfony missing-route snapshots so upstream line-number changes do not break the tests #4555
