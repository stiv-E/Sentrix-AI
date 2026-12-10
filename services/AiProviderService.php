<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'GeminiService.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'GroqService.php';

final class AiProviderService
{
    public static function selectedProvider(): string
    {
        $provider = strtolower(trim((string) (getenv('AI_PROVIDER') ?: 'groq')));
        return in_array($provider, ['groq', 'gemini'], true) ? $provider : 'groq';
    }

    public static function create(): GeminiService|GroqService
    {
        return self::selectedProvider() === 'gemini'
            ? new GeminiService()
            : new GroqService();
    }

    public static function chat(string $message, string $context, array $history = []): array
    {
        $service = self::create();
        if ($service instanceof GroqService) {
            return $service->chat($message, $context, $history);
        }
        return [
            'model' => trim(getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash'),
            'status' => 'completed',
            'reply' => $service->chat($message, $context, $history),
        ];
    }

    public static function analyzeImage(string $absoluteImagePath, string $mimeType, ?string $base64Data = null): array
    {
        $service = self::create();
        return $service->analyzeImage($absoluteImagePath, $mimeType, $base64Data);
    }
}
