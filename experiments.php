<?php
/*
 * Adapted from growthbook/growthbook-php src/Growthbook.php and src/Utf16.php
 * @93d7f48e52a9 (MIT). Kept: hash, inRange, inNamespace, getEqualWeights,
 * getBucketRanges, chooseVariation, and the UTF-16 FNV-1a hash, so PHP puts each
 * visitor in the same bucket as the JS copy in app/experiments/assign.js.
 * Changed: static methods became orima_experiments_* functions, and the
 * fast ASCII path uses the loop below instead of hash('fnv1a32').
 * orima_experiments_assign is Orima's own wrapper.
 */
if (!defined('ABSPATH')) exit;

// The UTF-16 code units of a UTF-8 string, like JavaScript sees them. An invalid byte becomes U+FFFD.
function orima_experiments_code_units($value) {
    $units = [];
    $length = strlen($value);
    $i = 0;
    while ($i < $length) {
        $byte = ord($value[$i]);
        if ($byte < 0x80) { $units[] = $byte; $i++; continue; }
        if ($byte >= 0xC2 && $byte <= 0xDF) { $count = 1; $code = $byte & 0x1F; $min = 0x80; }
        elseif ($byte >= 0xE0 && $byte <= 0xEF) { $count = 2; $code = $byte & 0x0F; $min = 0x800; }
        elseif ($byte >= 0xF0 && $byte <= 0xF4) { $count = 3; $code = $byte & 0x07; $min = 0x10000; }
        else { $units[] = 0xFFFD; $i++; continue; }
        $valid = true;
        for ($j = 1; $j <= $count; $j++) {
            if ($i + $j >= $length) { $valid = false; break; }
            $next = ord($value[$i + $j]);
            if (($next & 0xC0) !== 0x80) { $valid = false; break; }
            $code = ($code << 6) | ($next & 0x3F);
        }
        if (!$valid || $code < $min || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
            $units[] = 0xFFFD; $i++; continue;
        }
        if ($code >= 0x10000) {
            $code -= 0x10000;
            $units[] = 0xD800 | ($code >> 10);
            $units[] = 0xDC00 | ($code & 0x3FF);
        } else {
            $units[] = $code;
        }
        $i += $count + 1;
    }
    return $units;
}

function orima_experiments_fnv1a32($value) {
    $hash = 0x811C9DC5;
    foreach (orima_experiments_code_units($value) as $unit) {
        $hash ^= $unit;
        $hash = ($hash * 0x01000193) & 0xFFFFFFFF;
    }
    return $hash;
}

function orima_experiments_hash($seed, $value, $version) {
    if ($version === 2) return (orima_experiments_fnv1a32((string) orima_experiments_fnv1a32($seed . $value)) % 10000) / 10000;
    if ($version === 1) return (orima_experiments_fnv1a32($value . $seed) % 1000) / 1000;
    return null;
}

function orima_experiments_in_range($n, $range) {
    return $n >= $range[0] && $n < $range[1];
}

function orima_experiments_in_namespace($visitor, $namespace) {
    if (count($namespace) < 3) return false;
    $n = orima_experiments_hash('__' . $namespace[0], $visitor, 1);
    return $n !== null && $n >= $namespace[1] && $n < $namespace[2];
}

function orima_experiments_equal_weights($count) {
    return $count > 0 ? array_fill(0, $count, 1 / $count) : [];
}

function orima_experiments_bucket_ranges($count, $coverage = 1.0, $weights = null) {
    $coverage = max(0, min(1, (float) $coverage));
    if (!$weights || count($weights) !== $count) $weights = orima_experiments_equal_weights($count);
    $sum = array_sum($weights);
    if ($sum < 0.99 || $sum > 1.01) $weights = orima_experiments_equal_weights($count);
    $cumulative = 0;
    $ranges = [];
    foreach ($weights as $weight) {
        $start = $cumulative;
        $cumulative += $weight;
        $ranges[] = [$start, $start + $coverage * $weight];
    }
    return $ranges;
}

function orima_experiments_choose($n, $ranges) {
    foreach ($ranges as $i => $range) {
        if (orima_experiments_in_range($n, $range)) return (int) $i;
    }
    return -1;
}

// The variant index for one visitor in one test, or -1 when the visitor is outside it. Index 0 is the original page.
function orima_experiments_assign($seed, $visitor, $variations = 2, $coverage = 1.0, $weights = null, $namespace = null) {
    if (!is_string($seed) || $seed === '' || !is_string($visitor) || $visitor === '') return -1;
    if (!is_int($variations) || $variations < 2) return -1;
    if ($namespace && !orima_experiments_in_namespace($visitor, $namespace)) return -1;
    $n = orima_experiments_hash($seed, $visitor, 2);
    return orima_experiments_choose($n, orima_experiments_bucket_ranges($variations, $coverage, $weights));
}
