<?php

/* Verify stack depth capping at MAX_STACK_DEPTH (512):
 * - Exactly 512 frames: all 512 frames are kept with no [truncated].
 * - 513 frames: capped to 512 frames (511 real frames + [truncated]).
 * - Same two depths with a frameless internal call (str_contains($obj, "a")
 *   invoking __toString() on PHP 8.4+) straddling the 510 -> 512 boundary,
 *   which emits two frames in a single stack-walking iteration.
 */

const THROWS_PER_CASE = 500;

function leaf_512(): void
{
    for ($i = 0; $i < THROWS_PER_CASE; $i++) {
        try {
            throw new Exception();
        } catch (Exception $e) {
        }
    }
}

function recurse_512(int $depth): void
{
    if ($depth > 1) {
        recurse_512($depth - 1);
        return;
    }
    leaf_512();
}

function leaf_513(): void
{
    for ($i = 0; $i < THROWS_PER_CASE; $i++) {
        try {
            throw new Exception();
        } catch (Exception $e) {
        }
    }
}

function recurse_513(int $depth): void
{
    if ($depth > 1) {
        recurse_513($depth - 1);
        return;
    }
    leaf_513();
}

function leaf_frameless_512(): void
{
    for ($i = 0; $i < THROWS_PER_CASE; $i++) {
        try {
            throw new Exception();
        } catch (Exception $e) {
        }
    }
}

function recurse_frameless_512(int $depth): void
{
    if ($depth > 1) {
        recurse_frameless_512($depth - 1);
        return;
    }
    leaf_frameless_512();
}

class FramelessTrigger512
{
    public function __toString(): string
    {
        recurse_frameless_512(508);
        return "";
    }
}

function leaf_frameless_513(): void
{
    for ($i = 0; $i < THROWS_PER_CASE; $i++) {
        try {
            throw new Exception();
        } catch (Exception $e) {
        }
    }
}

function recurse_frameless_513(int $depth): void
{
    if ($depth > 1) {
        recurse_frameless_513($depth - 1);
        return;
    }
    leaf_frameless_513();
}

class FramelessTrigger513
{
    public function __toString(): string
    {
        recurse_frameless_513(508);
        return "";
    }
}

function call_frameless_513(): bool
{
    return str_contains(new FramelessTrigger513(), "a");
}

// 1. Exactly 512 normal frames: <?php + 510 * recurse_512 + leaf_512
recurse_512(510);

// 2. 513 normal frames: <?php + 511 * recurse_513 + leaf_513
recurse_513(511);

// 3. Exactly 512 frames with frameless call at 510 -> 512:
//    <?php + standard|str_contains + FramelessTrigger512::__toString + 508 * recurse_frameless_512 + leaf_frameless_512
$found1 = str_contains(new FramelessTrigger512(), "a");

// 4. 513 frames with frameless call at 510 -> 512:
//    <?php + call_frameless_513 + standard|str_contains + FramelessTrigger513::__toString + 508 * recurse_frameless_513 + leaf_frameless_513
$found2 = call_frameless_513();
