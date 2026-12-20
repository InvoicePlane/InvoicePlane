<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/*
 * InvoicePlane
 *
 * @author      InvoicePlane Developers & Contributors
 * @copyright   Copyright (c) 2012 - 2026 InvoicePlane.com
 * @license     https://invoiceplane.com/license.txt
 * @link        https://invoiceplane.com
 */

/**
 * The scale (number of decimals) a minor-unit multiplier stands for: 1 is 0, 100 is 2, 1000 is 3.
 */
function minor_unit_scale(int $minor_unit_multiplier): int
{
    if ($minor_unit_multiplier < 1) {
        throw new InvalidArgumentException('The minor-unit multiplier must be greater than zero.');
    }

    $scale = strlen((string) $minor_unit_multiplier) - 1;

    if ((string) $minor_unit_multiplier !== '1' . str_repeat('0', $scale)) {
        throw new InvalidArgumentException('The minor-unit multiplier must be a power of ten.');
    }

    return $scale;
}

/**
 * The integer that stands for a major-unit amount at the multiplier's scale, or null when the amount has more
 * decimals than the scale (it is not an integer at that scale, so it has no exact integer).
 *
 * The amount is read as text, never as a float, so no value is nudged by binary arithmetic.
 *
 * @throws InvalidArgumentException for a malformed amount, an invalid multiplier or an integer beyond PHP_INT_MAX
 */
function amount_to_exact_minor_units(int|float|string $amount, int $minor_unit_multiplier): ?int
{
    $scale = minor_unit_scale($minor_unit_multiplier);

    $text = is_float($amount) ? rtrim(rtrim(sprintf('%.12F', $amount), '0'), '.') : (string) $amount;

    if ( ! preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $text, $parts)) {
        throw new InvalidArgumentException('The amount must be a plain decimal number such as 12.34.');
    }

    $fraction = rtrim($parts[3] ?? '', '0');

    if (strlen($fraction) > $scale) {
        return null;
    }

    $digits = ltrim($parts[2] . str_pad($fraction, $scale, '0'), '0');
    $digits = $digits === '' ? '0' : $digits;

    $limit = (string) PHP_INT_MAX;

    if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
        throw new InvalidArgumentException('The amount is too large for an integer minor-unit amount.');
    }

    return $parts[1] === '-' ? -(int) $digits : (int) $digits;
}

/**
 * Convert a major-unit amount to its exact integer minor-unit amount.
 *
 * An amount with more decimals than the scale is refused, not rounded: a rounded integer is a different amount.
 *
 * @throws InvalidArgumentException
 */
function amount_to_minor_units(int|float|string $amount, int $minor_unit_multiplier): int
{
    $minor_units = amount_to_exact_minor_units($amount, $minor_unit_multiplier);

    if ($minor_units === null) {
        throw new InvalidArgumentException('The amount is not exactly representable with ' . minor_unit_scale($minor_unit_multiplier) . ' decimals.');
    }

    return $minor_units;
}

/**
 * Compare the integer observed at a payment handoff with the source decimal at the receiving system's scale.
 *
 * 'match'     the integer is exactly the source decimal at the scale
 * 'differs'   it is not (for example 100 times too large, or the sign flipped)
 * 'unchecked' the source decimal is not an integer at the scale, so there is nothing exact to compare with
 *
 * @throws InvalidArgumentException for a malformed source amount or an invalid multiplier
 */
function minor_units_readback_verdict(int $observed_integer, int|float|string $source_amount, int $minor_unit_multiplier): string
{
    $expected = amount_to_exact_minor_units($source_amount, $minor_unit_multiplier);

    if ($expected === null) {
        return 'unchecked';
    }

    return $expected === $observed_integer ? 'match' : 'differs';
}

/**
 * Convert a minor-unit amount to its major-unit representation.
 */
function amount_from_minor_units(int|float|string $amount, int $minor_unit_multiplier): float
{
    if ($minor_unit_multiplier < 1) {
        throw new InvalidArgumentException('The minor-unit multiplier must be greater than zero.');
    }

    return (float) $amount / $minor_unit_multiplier;
}
