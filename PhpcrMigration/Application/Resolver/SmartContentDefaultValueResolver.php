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

use Doctrine\DBAL\Exception as DBALException;
use Psr\Log\LoggerInterface;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FieldMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\ItemMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\OptionMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\SectionMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\TypedFormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\MetadataProviderInterface;
use Sulu\Bundle\AdminBundle\SmartContent\Configuration\ProviderConfigurationInterface;
use Sulu\Bundle\AdminBundle\SmartContent\SmartContentProviderInterface;

/**
 * Resolves the value the admin form stores for a smart content field the editor never changed,
 * the same as `smartContentConfigStore.getDefaultValue()` of the admin.
 */
class SmartContentDefaultValueResolver
{
    /**
     * @var array<string, array<string, FieldMetadata>> Smart content fields by "type.templateKey" and field name
     */
    private array $fields = [];

    /**
     * @var array<string, ProviderConfigurationInterface|null>
     */
    private array $providerConfigurations = [];

    /**
     * @param iterable<string, SmartContentProviderInterface> $smartContentProviders Indexed by the provider type
     * @param array<string, mixed> $templatesConfiguration Value of the sulu_admin.templates.configuration parameter
     */
    public function __construct(
        private readonly MetadataProviderInterface $formMetadataProvider,
        private readonly iterable $smartContentProviders,
        private readonly array $templatesConfiguration = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Returns the names of the smart content fields of a template, without the ones inside blocks.
     *
     * @return list<string>
     */
    public function getFieldNames(string $documentType, string $templateKey, string $locale): array
    {
        return \array_keys($this->getFields($documentType, $templateKey, $locale));
    }

    /**
     * Returns null if the provider of the field is unknown or its configuration cannot be read.
     *
     * @return array<string, mixed>|null
     */
    public function getDefaultValue(string $documentType, string $templateKey, string $locale, string $fieldName): ?array
    {
        $field = $this->getFields($documentType, $templateKey, $locale)[$fieldName] ?? null;
        if (null === $field) {
            return null;
        }

        $options = $field->getOptions();
        $providerType = $options['provider'] ?? null;
        $providerType = $providerType instanceof OptionMetadata ? $providerType->getValue() : 'pages';
        $configuration = \is_string($providerType) ? $this->getProviderConfiguration($providerType) : null;
        if (!$configuration instanceof ProviderConfigurationInterface) {
            return null;
        }

        $presentations = $options['present_as'] ?? null;
        $presentations = $presentations instanceof OptionMetadata ? $presentations->getValue() : null;
        $presentation = \is_array($presentations) ? (\array_values($presentations)[0] ?? null) : null;

        $sorting = $configuration->getSorting() ?? [];
        $sortBy = [] !== $sorting ? \array_values($sorting)[0]->getName() : null;

        $types = $configuration->getTypes() ?? [];

        return [
            'tags' => null,
            'types' => [] !== $types ? \array_values(\array_map(static fn ($type) => $type->getValue(), $types)) : null,
            'sortBy' => $sortBy,
            'presentAs' => $presentation instanceof OptionMetadata ? $presentation->getName() : null,
            'categories' => null,
            'dataSource' => null,
            'sortMethod' => null !== $sortBy ? 'asc' : null,
            'limitResult' => null,
            'tagOperator' => $configuration->hasTags() ? 'or' : null,
            'categoryOperator' => $configuration->hasCategories() ? 'or' : null,
            'audienceTargeting' => $configuration->hasAudienceTargeting() ? false : null,
            'includeSubFolders' => null !== $configuration->getDatasourceResourceKey() ? false : null,
        ];
    }

    /**
     * @return array<string, FieldMetadata>
     */
    private function getFields(string $documentType, string $templateKey, string $locale): array
    {
        $cacheKey = $documentType . '.' . $templateKey;
        if (\array_key_exists($cacheKey, $this->fields)) {
            return $this->fields[$cacheKey];
        }

        if (!\array_key_exists($documentType, $this->templatesConfiguration)) {
            return $this->fields[$cacheKey] = [];
        }

        $metadata = $this->formMetadataProvider->getMetadata($documentType, $locale, []);
        $form = $metadata instanceof TypedFormMetadata ? ($metadata->getForms()[$templateKey] ?? null) : null;

        return $this->fields[$cacheKey] = null !== $form ? $this->collectFields($form->getItems()) : [];
    }

    /**
     * @param ItemMetadata[] $items
     *
     * @return array<string, FieldMetadata>
     */
    private function collectFields(array $items): array
    {
        $fields = [];
        foreach ($items as $item) {
            if ($item instanceof SectionMetadata) {
                $fields = \array_merge($fields, $this->collectFields($item->getItems()));
            } elseif ($item instanceof FieldMetadata && 'smart_content' === $item->getType()) {
                $fields[$item->getName()] = $item;
            }
        }

        return $fields;
    }

    /**
     * A provider may query the database for its configuration, e.g. the media types, which fails while
     * its tables still have the Sulu 2 schema. Its fields then keep their missing value.
     */
    private function getProviderConfiguration(string $providerType): ?ProviderConfigurationInterface
    {
        if (\array_key_exists($providerType, $this->providerConfigurations)) {
            return $this->providerConfigurations[$providerType];
        }

        foreach ($this->smartContentProviders as $type => $provider) {
            if ($type !== $providerType) {
                continue;
            }

            try {
                return $this->providerConfigurations[$providerType] = $provider->getConfiguration();
            } catch (DBALException $exception) {
                $this->logger?->warning(
                    'The configuration of the smart content provider "{provider}" cannot be read, so its unsaved smart content fields stay empty: {message}',
                    ['provider' => $providerType, 'message' => $exception->getMessage(), 'exception' => $exception],
                );

                break;
            }
        }

        return $this->providerConfigurations[$providerType] = null;
    }
}
