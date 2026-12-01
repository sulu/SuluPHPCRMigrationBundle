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

namespace Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Parser;

use PHPCR\NodeInterface;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Extractor\LocaleExtractor;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Resolver\SmartContentDefaultValueResolver;

/**
 * Adds the admin default value for every smart content field of the template that was never saved,
 * because Sulu 3 renders a missing smart content value as an empty list, while Sulu 2 and the admin
 * treat it as the default filter.
 */
class SmartContentDefaultNodeParser implements NodeParserInterface
{
    public function __construct(
        private readonly LocaleExtractor $localeExtractor,
        private readonly SmartContentDefaultValueResolver $smartContentDefaultValueResolver,
    ) {
    }

    /**
     * @return array{localizations: array<string, array<string, mixed>>}|array{}
     */
    public function parse(NodeInterface $node, string $documentType): array
    {
        $localizations = [];
        foreach ($this->localeExtractor->extract($node) as $locale) {
            $templateKey = $this->getTemplateKey($node, $locale);
            if (null === $templateKey) {
                continue;
            }

            foreach ($this->smartContentDefaultValueResolver->getFieldNames($documentType, $templateKey, $locale) as $name) {
                if ($node->hasProperty(LocaleExtractor::I18N_PREFIX . $locale . '-' . $name)) {
                    continue;
                }

                $defaultValue = $this->smartContentDefaultValueResolver->getDefaultValue($documentType, $templateKey, $locale, $name);
                if (null !== $defaultValue) {
                    $localizations[$locale][$name] = $defaultValue;
                }
            }
        }

        return [] !== $localizations ? ['localizations' => $localizations] : [];
    }

    /**
     * Pages and articles store their template per locale, snippets once for all locales.
     */
    private function getTemplateKey(NodeInterface $node, string $locale): ?string
    {
        foreach ([LocaleExtractor::I18N_PREFIX . $locale . '-template', 'template'] as $templateProperty) {
            if (!$node->hasProperty($templateProperty)) {
                continue;
            }

            $value = $node->getPropertyValue($templateProperty);
            if (\is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return null;
    }
}
