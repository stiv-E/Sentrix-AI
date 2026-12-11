<?php

declare(strict_types=1);

function sentrixOperationalDeviceCondition(string $alias = 'd'): string
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/i', $alias)) {
        throw new InvalidArgumentException('Invalid device table alias.');
    }

    return "(
        {$alias}.data_source = 'live'
        OR (
            {$alias}.data_source = 'simulation'
            AND {$alias}.external_device_key LIKE 'BASELINE-%'
            AND NOT EXISTS (
                SELECT 1
                FROM devices live_device
                WHERE live_device.property_id = {$alias}.property_id
                    AND live_device.device_type = {$alias}.device_type
                    AND live_device.data_source = 'live'
                    AND live_device.deleted_at IS NULL
                    AND live_device.camera_location <=> {$alias}.camera_location
            )
        )
    )";
}

function sentrixOperationalEventCondition(string $alias = 'e'): string
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/i', $alias)) {
        throw new InvalidArgumentException('Invalid event table alias.');
    }

    return "({$alias}.source <> 'demonstration' OR {$alias}.external_reference LIKE 'BASELINE-%')";
}

function sentrixIsBaselineEvent(array $event): bool
{
    return str_starts_with((string) ($event['external_reference'] ?? ''), 'BASELINE-');
}
