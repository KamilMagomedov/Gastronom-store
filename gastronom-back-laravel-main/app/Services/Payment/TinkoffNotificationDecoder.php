<?php

namespace App\Services\Payment;

use App\Services\Payment\Exceptions\PaymentException;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use JsonException;

final class TinkoffNotificationDecoder
{
    private const MAX_BYTES = 65536;

    private const MAX_DEPTH = 64;

    public static function decode(string $body): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new PaymentException('Tinkoff notification too large');
        }

        // PHP counts the outer decoding context as an extra level. Only the root
        // needs an array interface for the gateway.
        $root = json_decode($body, false, self::MAX_DEPTH + 1);
        $invalidProperty = json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME;

        try {
            if ($invalidProperty) {
                // A valid JSON name starting with U+0000 cannot be a PHP object
                // property. Revalidate the entire body in native array mode.
                $root = json_decode($body, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
            }
            if ((! is_object($root) && ! $invalidProperty) || array_is_list((array) $root)) {
                throw new PaymentException('Invalid Tinkoff notification body');
            }
            [$entries, $kinds] = self::scan($body, checkNumbers: true);
        } catch (JsonException|MathException) {
            throw new PaymentException('Invalid Tinkoff notification body');
        }

        if (self::decodedEntries($root) !== $entries) {
            throw new PaymentException('Invalid Tinkoff notification body');
        }

        if ($invalidProperty) {
            self::restoreObjects($root, $kinds);
        }

        return (array) $root;
    }

    private static function decodedEntries(array|object $values): int
    {
        $count = 0;
        foreach ($values as $value) {
            $count++;
            if (is_array($value) || is_object($value)) {
                $count += self::decodedEntries($value);
            }
        }

        return $count;
    }

    /** Restore only container kinds on read. Historical responses are not new notifications. */
    public static function restoreStoredContainers(string $json, array $response): array
    {
        [$entries, $kinds] = self::scan($json, checkNumbers: false);
        if (count($response, COUNT_RECURSIVE) === $entries) {
            self::restoreObjects($response, $kinds);
        }

        return $response;
    }

    /**
     * Native associative decoding supports keys starting with U+0000. After the duplicate
     * check, containers visit the same opening delimiters in order. Skip the root.
     * Only {} and objects with consecutive numeric keys need help on re-encoding.
     */
    private static function restoreObjects(array &$values, string $kinds, int &$next = 1): void
    {
        foreach ($values as &$value) {
            if (! is_array($value)) {
                continue;
            }
            $object = $kinds[$next++] === '{';
            self::restoreObjects($value, $kinds, $next);
            if ($object && array_is_list($value)) {
                $value = (object) $value;
            }
        }
    }

    private static function checkNumber(string $literal): void
    {
        $number = json_decode($literal, flags: JSON_THROW_ON_ERROR);
        if (is_int($number)) {
            return;
        }

        // An integer decoded as a float already overflowed. Bound exponent expansion
        // before decimal arithmetic, even for zero with an arbitrarily long exponent.
        $e = stripos($literal, 'e');
        $exponent = $e === false ? '' : ltrim(substr($literal, $e + 1), '+-0');
        if (! is_finite($number) || ($e === false && ! str_contains($literal, '.'))
            || strlen($exponent) > 5 || (int) $exponent > strlen($literal) + 324) {
            throw new PaymentException('Tinkoff notification number out of range');
        }

        $exact = BigDecimal::of($literal);
        $stored = json_encode($number, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if ($exact->isLessThan(PHP_INT_MIN) || $exact->isGreaterThan(PHP_INT_MAX)
            || ! $exact->isEqualTo($stored)) {
            throw new PaymentException('Inexact Tinkoff notification number');
        }
    }

    /**
     * In valid JSON each nonempty container contributes one entry plus one per comma.
     * Decoding can only lose entries: a repeated decoded name overwrites an earlier member.
     * PHP has already validated the grammar. Record one byte per container and inspect
     * complete numeric tokens outside strings before accepting the native values.
     *
     * @return array{int, string}
     */
    private static function scan(string $body, bool $checkNumbers): array
    {
        $count = 0;
        $kinds = '';
        $inString = false;
        $length = strlen($body);
        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];
            if ($inString && $char === '\\') {
                $i++;
            } elseif ($char === '"') {
                $inString = ! $inString;
            } elseif (! $inString) {
                if ($char === ',') {
                    $count++;
                } elseif ($char === '{' || $char === '[') {
                    $kinds .= $char;
                    $next = $i + 1;
                    $next += strspn($body, " \t\r\n", $next);
                    if ($body[$next] !== '}' && $body[$next] !== ']') {
                        $count++;
                    }
                } elseif ($checkNumbers && ($char === '-' || ($char >= '0' && $char <= '9'))) {
                    $size = strspn($body, '0123456789+-.eE', $i);
                    self::checkNumber(substr($body, $i, $size));
                    $i += $size - 1;
                }
            }
        }

        return [$count, $kinds];
    }
}
