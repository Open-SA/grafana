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

namespace GlpiPlugin\Grafana;

use User;

/**
 * Maps a GLPI user to its dedicated Grafana account, for auth_mode =
 * per_user. Accounts are lazily provisioned: a row only ever exists for a
 * GLPI user once it actually needed one (ie. became covered by at least one
 * DashboardRight grant) — most instances will never have one row per GLPI
 * user, only per user who can actually see something.
 */
class UserMapping
{
    public static function getTable(): string
    {
        return 'glpi_plugin_grafana_users';
    }

    /**
     * Resolve the Grafana account mapping for a GLPI user, provisioning a
     * dedicated Grafana account on first call if none is mapped yet.
     *
     * @return array{id: int, users_id: int, grafana_user_id: int, grafana_username: string}|null
     *               null if provisioning failed (eg. the Grafana API is
     *               unreachable or the configured credential lacks Grafana
     *               Admin rights)
     */
    public static function ensureAccount(int $usersId): ?array
    {
        $existing = self::getForUser($usersId);
        if ($existing !== null) {
            return $existing;
        }

        if (!self::provisionAccount($usersId)) {
            return null;
        }

        return self::getForUser($usersId);
    }

    /**
     * @return array{id: int, users_id: int, grafana_user_id: int, grafana_username: string}|null
     */
    public static function getForUser(int $usersId): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['users_id' => $usersId],
            'LIMIT' => 1,
        ]);

        foreach ($iterator as $row) {
            return [
                'id'               => (int) $row['id'],
                'users_id'         => (int) $row['users_id'],
                'grafana_user_id'  => (int) $row['grafana_user_id'],
                'grafana_username' => (string) $row['grafana_username'],
            ];
        }

        return null;
    }

    private static function provisionAccount(int $usersId): bool
    {
        $user = new User();
        if (!$user->getFromDB($usersId)) {
            return false;
        }

        $login = $user->fields['name'] ?? '';
        if ($login === '') {
            return false;
        }

        $grafanaUserId = self::createOrAdoptGrafanaUser(new APIClient(), $user, $login);
        if ($grafanaUserId === null) {
            PluginLog::error(sprintf(
                'Could not provision a Grafana account for GLPI user #%d (login "%s") — see the API failure above.',
                $usersId,
                $login,
            ));

            return false;
        }

        /** @var \DBmysql $DB */
        global $DB;

        $inserted = (bool) $DB->insert(self::getTable(), [
            'users_id'         => $usersId,
            'grafana_user_id'  => $grafanaUserId,
            'grafana_username' => $login,
        ]);

        if (!$inserted) {
            PluginLog::error(sprintf(
                'Grafana account ready for user #%d (login "%s", id %d), but the mapping row insert failed.',
                $usersId,
                $login,
                $grafanaUserId,
            ));
        }

        return $inserted;
    }

    /**
     * Create a new Grafana account for this GLPI user. If creation fails
     * because an account with this login already exists in Grafana (eg. a
     * previous partial migration, or one set up manually beforehand), adopt
     * that existing account instead of giving up — same login, same
     * resulting identity either way.
     */
    private static function createOrAdoptGrafanaUser(APIClient $apiclient, User $user, string $login): ?int
    {
        $email = $user->getDefaultEmail();
        if (empty($email)) {
            $email = $login . '@glpi.invalid';
        }

        $displayName = trim($user->getFriendlyName());
        if ($displayName === '') {
            $displayName = $login;
        }

        $result = $apiclient->httpQuery('admin/users', [
            'json' => [
                'name'     => $displayName,
                'login'    => $login,
                'email'    => $email,
                // Random and discarded: in per_user mode, this account is
                // reached via auth.jwt/auth.proxy, not a password login. A
                // real password can be set later through Grafana's own
                // "forgot password" flow if direct native login is wanted.
                'password' => bin2hex(random_bytes(24)),
            ],
        ], 'POST');

        if (is_array($result) && !empty($result['id'])) {
            PluginLog::info(sprintf('Created a new Grafana account "%s" (grafana id %d).', $login, $result['id']));

            return (int) $result['id'];
        }

        $lookup = $apiclient->httpQuery('users/lookup', [
            'query' => ['loginOrEmail' => $login],
        ], 'GET');

        if (is_array($lookup) && !empty($lookup['id'])) {
            PluginLog::info(sprintf(
                'Adopted existing Grafana account "%s" (grafana id %d) — nothing in that account was modified.',
                $login,
                $lookup['id'],
            ));

            return (int) $lookup['id'];
        }

        return null;
    }
}
