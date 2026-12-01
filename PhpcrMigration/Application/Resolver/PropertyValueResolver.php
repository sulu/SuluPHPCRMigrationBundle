<?php

declare(strict_types=1);

/*
 * This file is part of Sulu.
 *
 * (c) Sulu GmbH
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Resolver;

use Jackalope\Property;
use PHPCR\NodeInterface;
use PHPCR\PropertyInterface;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Detector\FieldTypeDetectorInterface;

final class PropertyValueResolver
{
    private const SKIP_DECODE_FIELD_TYPES = ['text_line', 'text_area'];

    /**
     * Formats expected by Sulu 3's Date/DateTimePropertyResolver, which return null for anything else.
     *
     * @var array<string, string>
     */
    private const DATE_FIELD_FORMATS = [
        'date' => 'Y-m-d',
        'datetime' => 'Y-m-d\TH:i:s',
    ];

    /**
     * The media smart content of Sulu 2 stores the ids of the removed media types, Sulu 3 filters by the type name.
     *
     * @var array<int, string>
     */
    private const MEDIA_TYPE_NAMES = [
        1 => 'document',
        2 => 'image',
        3 => 'video',
        4 => 'audio',
    ];

    public function __construct(
        private readonly FieldTypeDetectorInterface $fieldTypeDetector,
    ) {
    }

    public function resolve(PropertyInterface $property, NodeInterface $node, string $documentType): mixed
    {
        $value = $property instanceof Property
            ? $property->getValueForStorage()
            : $property->getValue();

        $fieldType = $this->fieldTypeDetector->getType($documentType, $property->getName(), $node);

        if (null !== $fieldType && isset(self::DATE_FIELD_FORMATS[$fieldType])) {
            return $this->formatDate($value, self::DATE_FIELD_FORMATS[$fieldType]);
        }

        if ('number' === $fieldType && \is_string($value)) {
            return $this->parseNumber($value);
        }

        if (!\is_string($value) || '' === $value || '0' === $value) {
            return $value;
        }

        if (\in_array($fieldType, self::SKIP_DECODE_FIELD_TYPES, true)) {
            return $value;
        }

        $decoded = \json_decode($value, true);

        // Sulu 2 never JSON-encodes a plain string, so a decoded string is text that starts and ends with a quote
        if (\JSON_ERROR_NONE !== \json_last_error() || \is_string($decoded)) {
            return $value;
        }

        // A smart content without a "provider" param uses the pages provider in Sulu 2
        if ('smart_content' === $fieldType
            && \is_array($decoded)
            && 'media' === $this->fieldTypeDetector->getOption($documentType, $property->getName(), $node, 'provider')
        ) {
            return $this->migrateSmartContentTypes($decoded);
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $smartContent
     *
     * @return array<mixed>
     */
    private function migrateSmartContentTypes(array $smartContent): array
    {
        if (!\is_array($smartContent['types'] ?? null)) {
            return $smartContent;
        }

        $smartContent['types'] = \array_map(
            static fn (mixed $type): mixed => \is_int($type) ? (self::MEDIA_TYPE_NAMES[$type] ?? $type) : $type,
            $smartContent['types'],
        );

        return $smartContent;
    }

    /**
     * Sulu 2 stores the text of a number field as entered, e.g. "11,90 €", while the number field of Sulu 3
     * only accepts a number. Text without a number is kept, because dropping it would lose content.
     */
    private function parseNumber(string $value): int|float|string|null
    {
        if ('' === \trim($value)) {
            return null;
        }

        $number = \preg_replace('/[^\d,.\-]/', '', $value) ?? '';
        $decimalSeparator = \max((int) \strrpos($number, ','), (int) \strrpos($number, '.'));
        $separatorCount = \substr_count($number, ',') + \substr_count($number, '.');

        // A single separator or the last of two different ones is the decimal separator, any other is a thousands separator
        if (1 === $separatorCount || ($separatorCount > 1 && \str_contains($number, ',') && \str_contains($number, '.'))) {
            $number = \str_replace([',', '.'], '', \substr($number, 0, $decimalSeparator)) . '.' . \substr($number, $decimalSeparator + 1);
        } else {
            $number = \str_replace([',', '.'], '', $number);
        }

        if (!\is_numeric($number)) {
            return $value;
        }

        return \str_contains($number, '.') ? (float) $number : (int) $number;
    }

    private function formatDate(mixed $value, string $format): mixed
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if (\is_string($value) && \str_starts_with($value, '{')) {
            $decoded = \json_decode($value, true);
            if (\is_array($decoded)) {
                $value = $decoded;
            }
        }

        if (\is_array($value) && \is_string($value['date'] ?? null)) {
            $value = $value['date'];
        }

        if (\is_string($value)) {
            $parsed = \date_create_immutable($value);
            if (false === $parsed) {
                return $value;
            }
            $value = $parsed;
        }

        return $value instanceof \DateTimeInterface ? $value->format($format) : $value;
    }
}
