<?php

declare(strict_types=1);

/**
 * Tools the AI Analyst can call. Every query is limited to the signed-in user's
 * properties. No tool changes data: alert updates are only proposed here and
 * are saved by api/alert_action.php after the user taps Confirm.
 */
final class SentrixAnalystTools
{
    private ?array $pendingAction = null;

    public function __construct(private PDO $pdo, private array $user)
    {
    }

    public static function declarations(): array
    {
        $hours = ['type' => 'integer', 'description' => 'How many hours back to look, 1 to 720. Default 24.'];

        return [
            [
                'name' => 'list_recent_events',
                'description' => 'List security events (camera observations), newest first.',
                'parameters' => ['type' => 'object', 'properties' => ['hours' => $hours]],
            ],
            [
                'name' => 'list_alerts',
                'description' => 'List alerts with their alert_id, newest first.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'hours' => $hours,
                    'only_unreviewed' => ['type' => 'boolean', 'description' => 'True to list only alerts nobody has reviewed.'],
                ]],
            ],
            [
                'name' => 'get_camera_status',
                'description' => 'List cameras and devices with their connection status and when they were last seen.',
                'parameters' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'name' => 'propose_alert_update',
                'description' => 'Ask the user to confirm marking one alert as acknowledged or resolved. Nothing changes until they confirm.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'alert_id' => ['type' => 'integer'],
                        'status' => ['type' => 'string', 'enum' => ['acknowledged', 'resolved']],
                    ],
                    'required' => ['alert_id', 'status'],
                ],
            ],
        ];
    }

    public function pendingAction(): ?array
    {
        return $this->pendingAction;
    }

    public function execute(string $name, array $arguments): array
    {
        return match ($name) {
            'list_recent_events' => $this->recentEvents($arguments),
            'list_alerts' => $this->alerts($arguments),
            'get_camera_status' => $this->cameraStatus(),
            'propose_alert_update' => $this->proposeAlertUpdate($arguments),
            default => ['error' => 'Unknown tool.'],
        };
    }

    private function hours(array $arguments): int
    {
        return max(1, min(720, (int) ($arguments['hours'] ?? 24)));
    }

    private function databaseTime(): string
    {
        return (string) SentrixDatabase::fetchOne($this->pdo, 'SELECT CURRENT_TIMESTAMP AS now_time')['now_time'];
    }

    private function recentEvents(array $arguments): array
    {
        [$scope, $parameters] = sentrixPropertyScope($this->user);
        $hours = $this->hours($arguments);
        $rows = SentrixDatabase::fetchAll(
            $this->pdo,
            "SELECT e.title, LEFT(e.description, 300) AS description, e.severity,
                    e.resolution_status, e.occurred_at, p.name AS property_name, d.name AS device_name
             FROM events e
             INNER JOIN properties p ON p.id = e.property_id
             LEFT JOIN devices d ON d.id = e.device_id
             WHERE p.deleted_at IS NULL AND e.source <> 'demonstration'
                AND e.occurred_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL {$hours} HOUR)
                AND {$scope}
             ORDER BY e.occurred_at DESC
             LIMIT 20",
            $parameters
        );

        return ['time_now' => $this->databaseTime(), 'hours' => $hours, 'newest_first_max_20' => $rows];
    }

    private function alerts(array $arguments): array
    {
        [$scope, $parameters] = sentrixPropertyScope($this->user);
        $hours = $this->hours($arguments);
        $unreviewed = !empty($arguments['only_unreviewed']) ? "AND a.review_status = 'unreviewed'" : '';
        $rows = SentrixDatabase::fetchAll(
            $this->pdo,
            "SELECT a.id AS alert_id, a.title, LEFT(a.message, 300) AS message, a.severity,
                    a.review_status, a.created_at, p.name AS property_name
             FROM alerts a
             INNER JOIN properties p ON p.id = a.property_id
             LEFT JOIN events e ON e.id = a.event_id
             WHERE p.deleted_at IS NULL AND (a.event_id IS NULL OR e.source <> 'demonstration')
                AND a.created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL {$hours} HOUR)
                {$unreviewed}
                AND {$scope}
             ORDER BY a.created_at DESC
             LIMIT 20",
            $parameters
        );

        return ['time_now' => $this->databaseTime(), 'hours' => $hours, 'newest_first_max_20' => $rows];
    }

    private function cameraStatus(): array
    {
        [$scope, $parameters] = sentrixPropertyScope($this->user);
        $rows = SentrixDatabase::fetchAll(
            $this->pdo,
            "SELECT d.name, d.device_type, d.connection_status, d.last_seen_at, p.name AS property_name
             FROM devices d
             INNER JOIN properties p ON p.id = d.property_id
             WHERE d.deleted_at IS NULL AND d.data_source = 'live' AND p.deleted_at IS NULL
                AND {$scope}
             ORDER BY p.name, d.name
             LIMIT 50",
            $parameters
        );

        return [
            'time_now' => $this->databaseTime(),
            'note' => 'Status is the last recorded value. Judge freshness using last_seen_at.',
            'devices' => $rows,
        ];
    }

    private function proposeAlertUpdate(array $arguments): array
    {
        $alertId = (int) ($arguments['alert_id'] ?? 0);
        $status = (string) ($arguments['status'] ?? '');
        if ($this->pendingAction !== null) {
            return ['error' => 'Only one update can be proposed per message.'];
        }
        if (!in_array($status, ['acknowledged', 'resolved'], true)) {
            return ['error' => 'Status must be acknowledged or resolved.'];
        }

        [$scope, $parameters] = sentrixPropertyScope($this->user);
        $alert = SentrixDatabase::fetchOne(
            $this->pdo,
            "SELECT a.id, a.title, a.property_id, p.name AS property_name
             FROM alerts a
             INNER JOIN properties p ON p.id = a.property_id
             LEFT JOIN events e ON e.id = a.event_id
             WHERE a.id = ? AND p.deleted_at IS NULL
                AND (a.event_id IS NULL OR e.source <> 'demonstration')
                AND {$scope}",
            array_merge([$alertId], $parameters)
        );
        if ($alert === null || !sentrixCanReviewProperty($this->pdo, $this->user, (int) $alert['property_id'])) {
            return ['error' => 'That alert is not available for this user to update.'];
        }

        $this->pendingAction = [
            'alert_id' => (int) $alert['id'],
            'status' => $status,
            'label' => sprintf(
                'Mark alert #%d (%s, %s) as %s',
                $alert['id'],
                $alert['title'],
                $alert['property_name'],
                $status
            ),
        ];

        return ['result' => 'A Confirm button is now shown to the user. The alert has NOT been changed yet.'];
    }
}
