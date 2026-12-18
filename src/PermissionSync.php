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

use CronTask;

/**
 * Mirrors this plugin's DashboardRight grants (User/Group/Profile/Entity)
 * onto real per-user Grafana dashboard permissions, for auth_mode =
 * per_user. No Grafana Teams involved: a Group/Profile/Entity grant is
 * flattened down to its current concrete member users and pushed as
 * individual per-user permissions.
 *
 * Grafana's dashboard-permissions endpoint replaces the full permission
 * list in one call, so there is no separate bookkeeping needed to know what
 * to revoke: whoever this sync doesn't include for a dashboard simply isn't
 * sent again, and Grafana drops their access.
 */
class PermissionSync
{
    /**
     * Cron task info shown in Setup > Automatic actions.
     *
     * @return array{description?: string}
     */
    public static function cronInfo(string $name): array
    {
        return match ($name) {
            'syncpermissions' => [
                'description' => __('Sync Grafana dashboard permissions (per_user auth mode)', 'grafana'),
            ],
            default => [],
        };
    }

    /**
     * Drains SyncQueue: when a Profile_User/Group_User change is pending,
     * recomputes and pushes every dashboard-with-grants' permissions from
     * current GLPI state. No-op outside auth_mode = per_user.
     *
     * @return int -1 on error, 0 if nothing was pending, 1 on success
     */
    public static function cronSyncPermissions(CronTask $task): int
    {
        $markedAt = SyncQueue::markedSince();
        if ($markedAt === null) {
            return 0;
        }

        $config = Config::getConfig();
        if (($config['auth_mode'] ?? 'legacy') !== 'per_user') {
            // Nothing to sync in legacy mode — clear so a stale flag (eg.
            // from before an admin switched back to legacy) doesn't make
            // this run forever for no reason.
            SyncQueue::clear();
            return 0;
        }

        $uuids = DashboardRight::getAllGrantedDashboardUuids();
        PluginLog::info(sprintf(
            'Cron: draining sync queue (marked dirty at %s) — %d dashboard(s) to resync.',
            date('c', $markedAt),
            count($uuids),
        ));

        $ok = self::syncUuids($uuids);
        $task->addVolume(count($uuids));

        // Only clear if nothing marked the queue dirty again while this
        // ran: if the stored timestamp moved past what we read at the
        // start, a membership change happened mid-run and must wait for
        // the next tick rather than being silently dropped.
        if ($ok && SyncQueue::markedSince() === $markedAt) {
            SyncQueue::clear();
            PluginLog::info('Cron: sync queue drained successfully.');
        } elseif (!$ok) {
            PluginLog::error('Cron: sync queue drain finished with at least one failed dashboard — see above.');
        } else {
            PluginLog::info('Cron: queue was marked dirty again mid-run, left pending for the next tick.');
        }

        return $ok ? 1 : -1;
    }

    /**
     * Resync every dashboard with at least one grant, right now. Used both
     * by the legacy -> per_user migration trigger
     * (front/config.form.php) and, via syncUuids(), by the cron drain
     * (cronSyncPermissions()).
     */
    public static function syncAll(): bool
    {
        return self::syncUuids(DashboardRight::getAllGrantedDashboardUuids());
    }

    /**
     * @param string[] $dashboardUuids
     */
    private static function syncUuids(array $dashboardUuids): bool
    {
        $ok = true;
        foreach ($dashboardUuids as $uuid) {
            if (!self::syncDashboard($uuid)) {
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Recompute and push the full set of Grafana permissions for one
     * dashboard. No-op outside auth_mode = per_user — in legacy mode there
     * is a single shared Grafana identity, so there is no per-user
     * permission to mirror.
     */
    public static function syncDashboard(string $dashboardUuid): bool
    {
        $config = Config::getConfig();
        if (($config['auth_mode'] ?? 'legacy') !== 'per_user') {
            return true;
        }

        $items = [];
        foreach (self::resolveCoveredUsers($dashboardUuid) as $userId) {
            $mapping = UserMapping::ensureAccount($userId);
            if ($mapping === null) {
                // Couldn't provision this one user's Grafana account (API
                // down, credential lacks Grafana Admin, …) — skip them
                // rather than failing the whole dashboard's sync.
                continue;
            }

            $items[] = [
                'userId'     => $mapping['grafana_user_id'],
                'permission' => 1, // View
            ];
        }

        $apiclient = new APIClient();
        $result    = $apiclient->httpQuery(
            'dashboards/uid/' . rawurlencode($dashboardUuid) . '/permissions',
            ['json' => ['items' => $items]],
            'POST',
        );

        if ($result === false) {
            PluginLog::error(sprintf(
                'Failed to push permissions for dashboard "%s" (%d user(s) to grant) — see above.',
                $dashboardUuid,
                count($items),
            ));

            return false;
        }

        PluginLog::info(sprintf('Synced dashboard "%s": %d user(s) granted.', $dashboardUuid, count($items)));

        return true;
    }

    /**
     * Flatten this dashboard's grants down to the concrete set of GLPI user
     * ids currently covered by at least one of them.
     *
     * @return int[]
     */
    public static function resolveCoveredUsers(string $dashboardUuid): array
    {
        $userIds = [];

        foreach (DashboardRight::getGrantsForDashboard($dashboardUuid) as $grant) {
            $ids = match ($grant['actor_type']) {
                'User'    => [$grant['actor_id']],
                'Group'   => self::usersInGroup($grant['actor_id']),
                'Profile' => self::usersWithProfile($grant['actor_id']),
                'Entity'  => self::usersInEntity($grant['actor_id']),
                default   => [],
            };

            foreach ($ids as $id) {
                $userIds[$id] = true;
            }
        }

        return array_map('intval', array_keys($userIds));
    }

    /**
     * @return int[]
     */
    private static function usersInGroup(int $groupId): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $iterator = $DB->request([
            'SELECT' => 'users_id',
            'FROM'   => 'glpi_groups_users',
            'WHERE'  => ['groups_id' => $groupId],
        ]);

        return self::userIdColumn($iterator);
    }

    /**
     * @return int[]
     */
    private static function usersWithProfile(int $profileId): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $iterator = $DB->request([
            'SELECT'   => 'users_id',
            'DISTINCT' => true,
            'FROM'     => 'glpi_profiles_users',
            'WHERE'    => ['profiles_id' => $profileId],
        ]);

        return self::userIdColumn($iterator);
    }

    /**
     * Users whose profile assignment places them in this entity or one of
     * its descendants — entity scoping for rights purposes lives on
     * glpi_profiles_users.entities_id, there is no separate "user's entity"
     * field. Mirrors the ancestor-based cascade already used by
     * DashboardRight::buildOrConditions(), from the other direction.
     *
     * @return int[]
     */
    private static function usersInEntity(int $entityId): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $entityIds = getSonsOf('glpi_entities', $entityId);

        $iterator = $DB->request([
            'SELECT'   => 'users_id',
            'DISTINCT' => true,
            'FROM'     => 'glpi_profiles_users',
            'WHERE'    => ['entities_id' => $entityIds],
        ]);

        return self::userIdColumn($iterator);
    }

    /**
     * @return int[]
     */
    private static function userIdColumn(iterable $iterator): array
    {
        $ids = [];
        foreach ($iterator as $row) {
            $ids[] = (int) $row['users_id'];
        }

        return $ids;
    }
}
