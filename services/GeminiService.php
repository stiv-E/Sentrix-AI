<?php

declare(strict_types=1);

final class GeminiService
{
    private string $apiKey;
    private string $model;
    private string $baseUrl;

    public function __construct(?string $apiKey = null, ?string $model = null, ?string $baseUrl = null)
    {
        $this->apiKey = trim($apiKey ?? (getenv('GEMINI_API_KEY') ?: ''));
        $this->model = trim($model ?? (getenv('GEMINI_MODEL') ?: 'gemini-2.0-flash'));
        $this->baseUrl = rtrim(
            $baseUrl ?? (getenv('GEMINI_API_BASE_URL') ?: 'https://generativelanguage.googleapis.com/v1beta'),
            '/'
        );

        if ($this->apiKey === '') {
            throw new RuntimeException('Gemini credentials are not configured.');
        }
    }

    public function analyzeImage(string $absoluteImagePath, string $mimeType): array
    {
        if (!is_file($absoluteImagePath) || !is_readable($absoluteImagePath)) {
            throw new InvalidArgumentException('The image file is unavailable.');
        }

        $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mimeType, $allowedTypes, true)) {
            throw new InvalidArgumentException('Unsupported image format.');
        }

        $imageBytes = file_get_contents($absoluteImagePath);
        if ($imageBytes === false) {
            throw new RuntimeException('Unable to read the image file.');
        }

        $prompt = <<<'PROMPT'
Analyze this security camera image. Return only a valid JSON object with this exact structure:
{
  "description": "plain-language scene description",
  "person_count": null,
  "detected_objects": [],
  "confidence_values": null,
  "observations": []
}

Rules:
- person_count must be an integer or null.
- Do not identify or name people.
- Do not perform facial recognition.
- detected_objects must contain general object labels only.
- confidence_values must be an object or null.
- Include confidence values only if the model itself returns explicit confidence values.
- Observations must describe visual evidence, not a verified security incident.
PROMPT;

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inline_data' => [
                                'mime_type' => $mimeType,
                                'data' => base64_encode($imageBytes),
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ];

        $endpoint = $this->baseUrl . '/models/' . rawurlencode($this->model) . ':generateContent';
        $response = $this->request($endpoint, $payload);

        return [
            'model' => $this->model,
            'status' => 'completed',
            'analysis' => $this->validateAndNormalizeResponse($response),
        ];
    }

    private function request(string $endpoint, array $payload): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Unable to prepare the Gemini request.');
        }

        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        ]);

        $body = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($body === false) {
            error_log('SENTRIX Gemini request failed: transport error');
            throw new RuntimeException('Gemini request failed due to a connection error.');
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            error_log('SENTRIX Gemini request failed with HTTP ' . $httpStatus);
            throw new RuntimeException('Gemini rejected the analysis request.');
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            error_log('SENTRIX Gemini returned invalid JSON');
            throw new RuntimeException('Gemini returned an invalid response.');
        }

        return $decoded;
    }

    private function validateAndNormalizeResponse(array $response): array
    {
        $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Gemini returned no usable analysis text.');
        }

        $text = trim($text);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*/i', '', $text);
            $text = preg_replace('/\s*```$/', '', (string) $text);
        }

        $analysis = json_decode(trim($text), true);
        if (!is_array($analysis)) {
            throw new RuntimeException('Gemini response JSON could not be validated.');
        }

        $personCount = $analysis['person_count'] ?? null;
        if (!is_int($personCount) && $personCount !== null) {
            $personCount = null;
        }

        $detectedObjects = $analysis['detected_objects'] ?? [];
        if (!is_array($detectedObjects)) {
            $detectedObjects = [];
        }

        $confidence = $analysis['confidence_values'] ?? null;
        if (!is_array($confidence)) {
            $confidence = null;
        }

        $observations = $analysis['observations'] ?? [];
        if (!is_array($observations)) {
            $observations = [];
        }

        return [
            'description' => isset($analysis['description']) && is_string($analysis['description'])
                ? $analysis['description']
                : 'No description was returned.',
            'person_count' => $personCount,
            'detected_objects' => array_values(array_filter($detectedObjects, 'is_string')),
            'confidence_values' => $confidence,
            'observations' => array_values(array_filter($observations, 'is_string')),
        ];
    }
}
