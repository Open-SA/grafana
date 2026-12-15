<?php

/**
 * -------------------------------------------------------------------------
 * Grafana plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of Grafana.
 *
 * Grafana is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * Grafana is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Grafana. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2025 by Grafana plugin team.
 * @license   GPLv2 https://www.gnu.org/licenses/gpl-2.0.html
 * @link      https://github.com/Open-Sa/grafana
 * -------------------------------------------------------------------------
 */

use Config as GlpiConfig;
use Glpi\Message\MessageType;
use GlpiPlugin\Grafana\DashboardRight;
use GlpiPlugin\Grafana\PermissionSync;
use GlpiPlugin\Grafana\PluginLog;
use GlpiPlugin\Grafana\Token;
use GlpiPlugin\Grafana\UserMapping;

/**
 * Plugin install process
 *
 * @return boolean
 */
function plugin_grafana_install()
{

    global $DB;

    $version   = plugin_version_grafana();
    $migration = new Migration($version['version']);

    $default_charset = DBConnection::getDefaultCharset();
    $default_collation = DBConnection::getDefaultCollation();
    $default_key_sign = DBConnection::getDefaultPrimaryKeySignOption();

    $newTable = DashboardRight::getTable();
    $oldTable = 'glpi_plugin_grafana_profilerights';

    if (!$DB->tableExists($newTable)) {
        $migration->displayMessage("Installing $newTable");

        $query = "CREATE TABLE IF NOT EXISTS `$newTable` (
                     `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                     `dashboard_uuid` varchar(200) NOT NULL,
                     `actor_type` varchar(20) NOT NULL,
                     `actor_id` int {$default_key_sign} NOT NULL,
                     PRIMARY KEY (`id`),
                     UNIQUE KEY `dashboard_uuid_actor` (`dashboard_uuid`, `actor_type`, `actor_id`)
                  ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    if ($DB->tableExists($oldTable)) {
        $migration->displayMessage("Migrating profile rights from $oldTable to $newTable");

        // The bitmask check (`rights` & 1) is done in PHP, not in the WHERE clause:
        // DBmysqlIterator has no builder syntax for bitwise operators.
        $oldRows = $DB->request([
            'SELECT' => ['dashboard_uuid', 'profiles_id', 'rights'],
            'FROM'   => $oldTable,
        ]);

        foreach ($oldRows as $oldRow) {
            if (((int) $oldRow['rights'] & 1) === 0) {
                continue;
            }

            // Emulates the old INSERT IGNORE: skip rows already migrated by a
            // previous run.
            $alreadyMigrated = $DB->request([
                'FROM'  => $newTable,
                'WHERE' => [
                    'dashboard_uuid' => $oldRow['dashboard_uuid'],
                    'actor_type'     => 'Profile',
                    'actor_id'       => $oldRow['profiles_id'],
                ],
                'LIMIT' => 1,
            ]);

            if (count($alreadyMigrated) === 0) {
                $DB->insert($newTable, [
                    'dashboard_uuid' => $oldRow['dashboard_uuid'],
                    'actor_type'     => 'Profile',
                    'actor_id'       => $oldRow['profiles_id'],
                ]);
            }
        }

        $migration->dropTable($oldTable);
    }

    // Default tab actors table — added in 1.3.0, runs on upgrade too
    $defaultTabTable = 'glpi_plugin_grafana_defaulttabs';
    if (!$DB->tableExists($defaultTabTable)) {
        $migration->displayMessage("Installing $defaultTabTable");

        $query = "CREATE TABLE IF NOT EXISTS `$defaultTabTable` (
                     `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                     `actor_type` varchar(20) NOT NULL,
                     `actor_id` int {$default_key_sign} NOT NULL,
                     PRIMARY KEY (`id`),
                     UNIQUE KEY `actor_type_actor_id` (`actor_type`, `actor_id`)
                  ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    // Default dashboard actors table — one preferred dashboard per actor
    $defaultDashboardTable = 'glpi_plugin_grafana_defaultdashboards';
    if (!$DB->tableExists($defaultDashboardTable)) {
        $migration->displayMessage("Installing $defaultDashboardTable");

        $query = "CREATE TABLE IF NOT EXISTS `$defaultDashboardTable` (
                     `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                     `actor_type` varchar(20) NOT NULL,
                     `actor_id` int {$default_key_sign} NOT NULL,
                     `dashboard_uuid` varchar(200) NOT NULL,
                     PRIMARY KEY (`id`),
                     UNIQUE KEY `actor_type_actor_id` (`actor_type`, `actor_id`)
                  ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    // Grafana account mapping — one row per GLPI user with an actual
    // Grafana account, for auth_mode = per_user. Rows are lazy-provisioned
    // (UserMapping::ensureAccount()), never created up front for every GLPI
    // user, so this table starts empty.
    $usersTable = UserMapping::getTable();
    if (!$DB->tableExists($usersTable)) {
        $migration->displayMessage("Installing $usersTable");

        $query = "CREATE TABLE IF NOT EXISTS `$usersTable` (
                     `id` int {$default_key_sign} NOT NULL AUTO_INCREMENT,
                     `users_id` int {$default_key_sign} NOT NULL,
                     `grafana_user_id` int {$default_key_sign} NOT NULL,
                     `grafana_username` varchar(255) NOT NULL,
                     PRIMARY KEY (`id`),
                     UNIQUE KEY `users_id` (`users_id`)
                  ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    $migration->executeMigration();

    // Drains SyncQueue (piece 6) — register() itself no-ops if already
    // registered, so this is safe to run again on every upgrade.
    CronTask::register(
        PermissionSync::class,
        'syncpermissions',
        MINUTE_TIMESTAMP,
        ['state' => CronTask::STATE_WAITING],
    );

    // Only insert missing keys — setConfigurationValues does an upsert, so we
    // must guard existing values to avoid wiping the config on upgrade.
    $existing = GlpiConfig::getConfigurationValues('plugin:grafana');

    // 'url' has existed since the plugin's very first version, so its
    // absence means there is no prior config row at all — a real fresh
    // install, not an upgrade. Only a fresh install gets the secure
    // defaults (per_user + proxy): an upgrade must keep behaving exactly
    // as it did before, since the admin never opted into either.
    $isFreshInstall = !array_key_exists('url', $existing);
    PluginLog::info($isFreshInstall
        ? 'Fresh install — defaulting to auth_mode=per_user with the reverse proxy enabled.'
        : 'Upgrade of an existing install — keeping prior auth_mode/proxy settings untouched.');

    foreach (
        [
            'url'                => '',
            'token'              => '',
            'username'           => '',
            'token_lifetime'     => 10,
            'auth_mode'          => $isFreshInstall ? 'per_user' : 'legacy',
            'sync_pending_since' => '',
            'proxy_enabled'      => $isFreshInstall ? 1 : 0,
            'proxy_embed_path'   => '/embed',
            'proxy_base_url'     => '',
        ] as $key => $default
    ) {
        if (!array_key_exists($key, $existing)) {
            GlpiConfig::setConfigurationValues('plugin:grafana', [$key => $default]);
        }
    }

    // Migrate keys from files to DB if needed, or generate a new pair
    $existing = GlpiConfig::getConfigurationValues('plugin:grafana');
    if (empty($existing['private_key']) || empty($existing['public_key'])) {
        $keysDir          = GLPI_PLUGIN_DOC_DIR . '/grafana/keys';
        $private_key_path = $keysDir . '/private_key.pem';
        $public_key_path  = $keysDir . '/public_key.pem';

        if (file_exists($private_key_path) && file_exists($public_key_path)) {
            $migration->displayMessage('Grafana plugin: migrating RSA keys from files to database');
            PluginLog::info('Migrated RSA signing keys from files to the database.');
            $private_key = file_get_contents($private_key_path);
            $public_key  = file_get_contents($public_key_path);
        } else {
            $migration->displayMessage('Grafana plugin: generating RSA key pair');
            $key_pair = Token::generateKeyPair();
            if ($key_pair === false) {
                $migration->addMessage(MessageType::Notice, 'Grafana plugin: could not generate RSA key pair. ' . openssl_error_string());
                PluginLog::error('Could not generate RSA key pair: ' . openssl_error_string());
                return false;
            }
            PluginLog::info('Generated a new RSA signing key pair.');
            $private_key = $key_pair['private_key'];
            $public_key  = $key_pair['public_key'];
        }

        GlpiConfig::setConfigurationValues('plugin:grafana', [
            'private_key' => $private_key,
            'public_key'  => $public_key,
        ]);

        // Clean up legacy key files
        if (file_exists($private_key_path)) {
            unlink($private_key_path);
        }
        if (file_exists($public_key_path)) {
            unlink($public_key_path);
        }
        $legacyParent = GLPI_PLUGIN_DOC_DIR . '/grafana';
        if (is_dir($keysDir) && count(scandir($keysDir)) === 2) {
            rmdir($keysDir);
        }
        if (is_dir($legacyParent) && count(scandir($legacyParent)) === 2) {
            rmdir($legacyParent);
        }
    }

    // Shared secret the reverse-proxy setup uses to tell GLPI-originated
    // traffic apart from anyone hitting Grafana's own URL directly (see
    // README: the nginx/Apache example on the Grafana side only trusts
    // the X-WEBAUTH-USER header when this value is also present). Not
    // tied to proxy_enabled — generated unconditionally so it already
    // exists by the time an admin turns the proxy on later.
    $existing = GlpiConfig::getConfigurationValues('plugin:grafana');
    if (empty($existing['proxy_secret'])) {
        GlpiConfig::setConfigurationValues('plugin:grafana', [
            'proxy_secret' => bin2hex(random_bytes(32)),
        ]);
        PluginLog::info('Generated a new reverse-proxy shared secret.');
    }

    return true;
}

/**
 * Plugin uninstall process
 *
 * @return boolean
 */
function plugin_grafana_uninstall()
{
    global $DB;

    PluginLog::info('Plugin uninstall started — deleting config, tables and any per-user Grafana account mappings.');

    $config = new GlpiConfig();
    $config->deleteByCriteria(['context' => 'plugin:grafana']);

    CronTask::unregister('grafana');

    $DB->dropTable(DashboardRight::getTable(), true);
    $DB->dropTable('glpi_plugin_grafana_defaulttabs', true);
    $DB->dropTable('glpi_plugin_grafana_defaultdashboards', true);
    $DB->dropTable('glpi_plugin_grafana_profilerights', true);
    $DB->dropTable(UserMapping::getTable(), true);

    // Clean up legacy key files if they were not migrated to the database
    $keysDir = GLPI_PLUGIN_DOC_DIR . '/grafana/keys';
    foreach (['private_key.pem', 'public_key.pem'] as $file) {
        $path = $keysDir . '/' . $file;
        if (file_exists($path)) {
            unlink($path);
        }
    }
    if (is_dir($keysDir) && count(scandir($keysDir)) === 2) {
        rmdir($keysDir);
    }
    $legacyDir = GLPI_PLUGIN_DOC_DIR . '/grafana';
    if (is_dir($legacyDir) && count(scandir($legacyDir)) === 2) {
        rmdir($legacyDir);
    }


    return true;
}
