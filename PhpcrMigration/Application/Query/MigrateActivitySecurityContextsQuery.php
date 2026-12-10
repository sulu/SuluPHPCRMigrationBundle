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

namespace Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Query;

use Doctrine\DBAL\Connection;
use Sulu\Bundle\PhpcrMigrationBundle\PhpcrMigration\Application\Repository\EntityRepositoryInterface;

/**
 * Renames the Sulu 2.6 security contexts of the activities the same way as MigratePermissionContextsQuery renames
 * the permissions, because the activity list only shows activities whose security context matches a permission
 * of the user.
 */
class MigrateActivitySecurityContextsQuery implements PostMigrationQueryInterface
{
    private const RENAMES = [
        ['sulu.modules.articles', 'sulu.article.articles', 'sulu.modules.articles%'],
        ['sulu.global.snippets', 'sulu.snippet.snippets', 'sulu.global.snippets'],
        ['.default-snippets', '.snippet-areas', 'sulu.webspaces.%.default-snippets'],
    ];

    public function __construct(
        private readonly EntityRepositoryInterface $entityRepository,
    ) {
    }

    public function execute(Connection $connection): void
    {
        if (!$this->entityRepository->tableExists('ac_activities')) {
            return;
        }

        foreach (self::RENAMES as [$old, $new, $pattern]) {
            $connection->executeStatement(
                'UPDATE ac_activities SET resourceSecurityContext = REPLACE(resourceSecurityContext, :old, :new) WHERE resourceSecurityContext LIKE :pattern',
                ['old' => $old, 'new' => $new, 'pattern' => $pattern]
            );
        }
    }
}
