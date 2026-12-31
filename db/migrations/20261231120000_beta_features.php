<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Beta features (common/libs/BetaFeatures/BetaFeatures.php): for each beta in its registry, by id, what the server's
 * administrator has set (betaFeatures), what a business has (betaFeaturesInstances) and each person's own choice in each
 * business (betaFeaturesUsers). No row is the same as nothing set: hidden, off and not chosen. The modes are strings, not
 * database enums, so that another can be added without a migration.
 */
final class BetaFeatures extends AbstractMigration
{
    public function change(): void
    {
        $this->table('betaFeatures', ['id' => 'betaFeatures_id'])
            ->addColumn('betaFeatures_beta', 'string', ['null' => false, 'limit' => 50, 'comment' => 'Its id in common/libs/BetaFeatures/betas.php'])
            ->addColumn('betaFeatures_mode', 'string', ['null' => false, 'default' => 'hidden', 'limit' => 20, 'comment' => 'hidden, all, chosen (betaFeaturesInstances_allowed) or only (the old way is retired everywhere)'])
            ->addColumn('betaFeatures_feedbackUrl', 'string', ['null' => true, 'default' => null, 'limit' => 255, 'comment' => 'Where its Send feedback link goes'])
            ->addIndex(['betaFeatures_beta'], ['unique' => true])
            ->create();
        $this->table('betaFeaturesInstances', ['id' => 'betaFeaturesInstances_id'])
            ->addColumn('instances_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('betaFeaturesInstances_beta', 'string', ['null' => false, 'limit' => 50])
            ->addColumn('betaFeaturesInstances_allowed', 'boolean', ['null' => false, 'default' => 0, 'comment' => 'Chosen by a server admin to have it, when it is for chosen businesses only'])
            ->addColumn('betaFeaturesInstances_mode', 'string', ['null' => false, 'default' => 'off', 'limit' => 20, 'comment' => 'off, offer, on (everyone, who can each switch back) or only (the old way is retired)'])
            ->addColumn('betaFeaturesInstances_offer', 'text', ['null' => true, 'default' => null, 'comment' => 'JSON: who it is offered to {to: everyone, roles or people, ids: []}. Null is everyone'])
            ->addIndex(['instances_id', 'betaFeaturesInstances_beta'], ['unique' => true])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('betaFeaturesUsers', ['id' => 'betaFeaturesUsers_id'])
            ->addColumn('instances_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('users_userid', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('betaFeaturesUsers_beta', 'string', ['null' => false, 'limit' => 50])
            ->addColumn('betaFeaturesUsers_choice', 'string', ['null' => true, 'default' => null, 'limit' => 10, 'comment' => 'in, out (switched back) or null if they have not chosen'])
            ->addColumn('betaFeaturesUsers_dismissed', 'timestamp', ['null' => true, 'default' => null, 'comment' => 'When they said "Not now" to the invitation'])
            ->addColumn('betaFeaturesUsers_lastUsed', 'timestamp', ['null' => true, 'default' => null, 'comment' => 'When they last used it'])
            ->addIndex(['instances_id', 'users_userid', 'betaFeaturesUsers_beta'], ['unique' => true])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
