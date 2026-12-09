<?php

declare(strict_types=1);

function sentrixClassifyImageAnalysis(array $analysis): string
{
    if (is_int($analysis['person_count'] ?? null) && $analysis['person_count'] > 0) {
        return 'person_presence';
    }

    $objects = array_map(
        static fn (string $object): string => strtolower($object),
        array_filter($analysis['detected_objects'] ?? [], 'is_string')
    );
    foreach ($objects as $object) {
        if (preg_match('/\b(vehicle|car|truck|bus|motorcycle|bicycle|van)\b/', $object)) {
            return 'vehicle_presence';
        }
    }

    return $objects ? 'object_observed' : 'image_analysis';
}

function sentrixRecommendedAction(string $severity): string
{
    return match ($severity) {
        'critical' => 'Verify the image promptly and follow the property incident response procedure.',
        'high' => 'Review the evidence and contact the property owner if further action is warranted.',
        'medium' => 'Review the observation and decide whether follow-up is needed.',
        'low' => 'Review the observation when practical.',
        default => 'Treat this as an informational observation; it is not a verified incident.',
    };
}

function sentrixSeverityReason(?array $rule, string $category): string
{
    if ($rule === null) {
        return 'No configured alert rule matched this category; the observation remains informational.';
    }

    return sprintf(
        'Property rule for %s assigned %s severity.',
        str_replace('_', ' ', $category),
        $rule['severity']
    );
}
