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

namespace Sulu\Bundle\PhpcrMigrationBundle\Tests\Unit\PhpcrMigration\Application\Resolver;

use PHPCR\NodeInterface;
use PHPCR\PropertyInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Detector\FieldTypeDetectorInterface;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Resolver\PropertyValueResolver;

#[CoversClass(PropertyValueResolver::class)]
final class PropertyValueResolverNumberTest extends TestCase
{
    use ProphecyTrait;

    #[DataProvider('provideNumbers')]
    public function testParsesTheTextOfANumberField(mixed $value, int|float|string|null $expected): void
    {
        self::assertSame($expected, $this->resolve('number', $value));
    }

    /**
     * @return iterable<string, array{mixed, int|float|string|null}>
     */
    public static function provideNumbers(): iterable
    {
        yield 'integer' => ['12', 12];
        yield 'zero' => ['0', 0];
        yield 'decimal point' => ['7.90', 7.9];
        yield 'decimal comma' => ['7,90', 7.9];
        yield 'currency' => ['11,90 €', 11.9];
        yield 'leading currency' => ['€ 59,40', 59.4];
        yield 'negative' => ['-3,5', -3.5];
        yield 'thousands point and decimal comma' => ['1.234,56', 1234.56];
        yield 'thousands comma and decimal point' => ['1,234.56', 1234.56];
        yield 'thousands points' => ['1.234.567', 1234567];
        yield 'empty' => ['', null];
        yield 'whitespace' => [' ', null];
        yield 'text without a number' => ['auf Anfrage', 'auf Anfrage'];
        yield 'already a number' => [11.9, 11.9];
        yield 'null' => [null, null];
    }

    public function testKeepsTheTextOfOtherFields(): void
    {
        self::assertSame('7,90', $this->resolve('text_line', '7,90'));
        self::assertSame('7,90', $this->resolve(null, '7,90'));
    }

    private function resolve(?string $fieldType, mixed $value): mixed
    {
        $node = $this->prophesize(NodeInterface::class)->reveal();
        $detector = $this->prophesize(FieldTypeDetectorInterface::class);
        $detector->getType('article', 'i18n:de-price', $node)->willReturn($fieldType);

        $property = $this->prophesize(PropertyInterface::class);
        $property->getName()->willReturn('i18n:de-price');
        $property->getValue()->willReturn($value);

        return (new PropertyValueResolver($detector->reveal()))->resolve($property->reveal(), $node, 'article');
    }
}
