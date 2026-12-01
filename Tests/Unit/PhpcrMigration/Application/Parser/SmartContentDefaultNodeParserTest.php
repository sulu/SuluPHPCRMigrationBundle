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

namespace Sulu\Bundle\PhpcrMigrationBundle\Tests\Unit\PhpcrMigration\Application\Parser;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use PHPCR\NodeInterface;
use PHPCR\PropertyInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\OptionMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\SectionMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\TypedFormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\MetadataProviderInterface;
use Sulu\Bundle\AdminBundle\SmartContent\Configuration\Builder;
use Sulu\Bundle\AdminBundle\SmartContent\SmartContentProviderInterface;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Extractor\LocaleExtractor;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Parser\SmartContentDefaultNodeParser;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Resolver\SmartContentDefaultValueResolver;

#[CoversClass(SmartContentDefaultNodeParser::class)]
#[CoversClass(SmartContentDefaultValueResolver::class)]
final class SmartContentDefaultNodeParserTest extends TestCase
{
    use ProphecyTrait;

    public function testAddsTheAdminDefaultForAnUnsavedSmartContent(): void
    {
        $node = $this->createNode([
            'i18n:de-title' => 'München',
            'i18n:de-template' => 'overview',
            'i18n:de-created' => '2024-09-18',
        ]);

        self::assertSame(
            ['localizations' => ['de' => ['articles' => [
                'tags' => null,
                'types' => ['article', 'author'],
                'sortBy' => 'published',
                'presentAs' => 'two-columns',
                'categories' => null,
                'dataSource' => null,
                'sortMethod' => 'asc',
                'limitResult' => null,
                'tagOperator' => 'or',
                'categoryOperator' => 'or',
                'audienceTargeting' => null,
                'includeSubFolders' => false,
            ]]]],
            $this->createParser()->parse($node, 'page'),
        );
    }

    public function testKeepsASavedSmartContent(): void
    {
        $node = $this->createNode([
            'i18n:de-title' => 'München',
            'i18n:de-template' => 'overview',
            'i18n:de-created' => '2024-09-18',
            'i18n:de-articles' => '{"dataSource":"123"}',
        ]);

        self::assertSame([], $this->createParser()->parse($node, 'page'));
        $this->articleProvider->getConfiguration()->shouldNotHaveBeenCalled();
    }

    public function testSkipsAFieldWhoseProviderConfigurationCannotBeRead(): void
    {
        $node = $this->createNode([
            'i18n:de-title' => 'Downloads',
            'i18n:de-template' => 'downloads',
            'i18n:de-created' => '2024-09-18',
        ]);

        $logger = $this->prophesize(LoggerInterface::class);
        $parser = $this->createParser($logger->reveal());
        $this->mediaProvider->getConfiguration()->willThrow(
            new InvalidFieldNameException($this->prophesize(DriverException::class)->reveal(), null),
        );

        self::assertSame([], $parser->parse($node, 'page'));
        self::assertSame([], $parser->parse($node, 'page'));
        $this->mediaProvider->getConfiguration()->shouldHaveBeenCalledOnce();
        $logger->warning(Argument::containingString('cannot be read'), Argument::withEntry('provider', 'media'))
            ->shouldHaveBeenCalledOnce();
    }

    public function testIgnoresATemplateWithoutSmartContent(): void
    {
        $node = $this->createNode([
            'i18n:de-title' => 'Impressum',
            'i18n:de-template' => 'default',
            'i18n:de-created' => '2024-09-18',
        ]);

        self::assertSame([], $this->createParser()->parse($node, 'page'));
    }

    public function testIgnoresATypeWithoutTemplates(): void
    {
        $node = $this->createNode([
            'i18n:de-title' => 'München',
            'i18n:de-template' => 'overview',
            'i18n:de-created' => '2024-09-18',
        ]);

        self::assertSame([], $this->createParser()->parse($node, 'custom_url'));
    }

    public function testLeavesOutTheKeysOfDisabledProviderFeatures(): void
    {
        $node = $this->createNode([
            'i18n:de-title' => 'Downloads',
            'i18n:de-template' => 'downloads',
            'i18n:de-created' => '2024-09-18',
        ]);

        self::assertSame(
            ['localizations' => ['de' => ['downloads' => [
                'tags' => null,
                'types' => null,
                'sortBy' => null,
                'presentAs' => null,
                'categories' => null,
                'dataSource' => null,
                'sortMethod' => null,
                'limitResult' => null,
                'tagOperator' => null,
                'categoryOperator' => null,
                'audienceTargeting' => null,
                'includeSubFolders' => null,
            ]]]],
            $this->createParser()->parse($node, 'page'),
        );
    }

    /**
     * @var ObjectProphecy<SmartContentProviderInterface>
     */
    private ObjectProphecy $articleProvider;

    /**
     * @var ObjectProphecy<SmartContentProviderInterface>
     */
    private ObjectProphecy $mediaProvider;

    private function createParser(?LoggerInterface $logger = null): SmartContentDefaultNodeParser
    {
        $articles = new FieldMetadata('articles');
        $articles->setType('smart_content');
        $articles->addOption($this->createOption('provider', 'articles'));
        $presentAs = $this->createOption('present_as', null);
        $presentAs->addValueOption($this->createOption('two-columns', 'Two columns'));
        $presentAs->addValueOption($this->createOption('list', 'List'));
        $articles->addOption($presentAs);

        $overviewSection = new SectionMetadata('overview');
        $overviewSection->addItem($articles);

        $title = new FieldMetadata('title');
        $title->setType('text_line');

        $overview = new FormMetadata();
        $overview->setKey('overview');
        $overview->setItems(['title' => $title, 'overview' => $overviewSection]);

        $defaultForm = new FormMetadata();
        $defaultForm->setKey('default');
        $defaultForm->setItems(['title' => $title]);

        $downloads = new FieldMetadata('downloads');
        $downloads->setType('smart_content');
        $downloads->addOption($this->createOption('provider', 'media'));

        $downloadsForm = new FormMetadata();
        $downloadsForm->setKey('downloads');
        $downloadsForm->setItems(['downloads' => $downloads]);

        $typedForm = new TypedFormMetadata();
        $typedForm->addForm('overview', $overview);
        $typedForm->addForm('default', $defaultForm);
        $typedForm->addForm('downloads', $downloadsForm);

        $metadataProvider = $this->prophesize(MetadataProviderInterface::class);
        $metadataProvider->getMetadata('page', Argument::any(), Argument::any())->willReturn($typedForm);

        $this->articleProvider = $this->prophesize(SmartContentProviderInterface::class);
        $this->articleProvider->getConfiguration()->willReturn(
            Builder::create()
                ->enableTypes([['type' => 'article', 'title' => 'Article'], ['type' => 'author', 'title' => 'Author']])
                ->enableSorting([['column' => 'published', 'title' => 'Published'], ['column' => 'title', 'title' => 'Title']])
                ->enableTags()
                ->enableCategories()
                ->enableDatasource('pages', 'pages', 'column_list')
                ->getConfiguration(),
        );

        $this->mediaProvider = $this->prophesize(SmartContentProviderInterface::class);
        $this->mediaProvider->getConfiguration()->willReturn(Builder::create()->getConfiguration());

        return new SmartContentDefaultNodeParser(
            new LocaleExtractor(),
            new SmartContentDefaultValueResolver(
                $metadataProvider->reveal(),
                ['articles' => $this->articleProvider->reveal(), 'media' => $this->mediaProvider->reveal()],
                ['page' => []],
                $logger,
            ),
        );
    }

    private function createOption(string $name, ?string $value): OptionMetadata
    {
        $option = new OptionMetadata();
        $option->setName($name);
        $option->setValue($value);

        return $option;
    }

    /**
     * @param array<string, string> $values
     */
    private function createNode(array $values): NodeInterface
    {
        $properties = [];
        foreach ($values as $name => $value) {
            $property = $this->prophesize(PropertyInterface::class);
            $property->getName()->willReturn($name);
            $property->getValue()->willReturn($value);
            $properties[$name] = $property->reveal();
        }

        $node = $this->prophesize(NodeInterface::class);
        $node->getIdentifier()->willReturn(\md5(\serialize($values)));
        $node->getProperties()->willReturn($properties);
        $node->getProperties(Argument::type('string'))->will(
            function(array $args) use ($properties) {
                $suffix = \substr((string) $args[0], \strlen('i18n:*'));

                return \array_filter(
                    $properties,
                    static fn (string $name) => \str_ends_with($name, $suffix),
                    \ARRAY_FILTER_USE_KEY,
                );
            }
        );
        $node->hasProperty(Argument::any())->will(
            fn (array $args) => \array_key_exists($args[0], $properties)
        );
        $node->getPropertyValue(Argument::any())->will(
            fn (array $args) => $properties[$args[0]]->getValue()
        );

        return $node->reveal();
    }
}
