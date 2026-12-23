<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Process;
use UnexpectedValueException;

class FaceRecognitionService
{
    public const MODEL_VERSION = 'opencv-sface-yunet-2021dec-2023mar';

    /**
     * @return array{status: string, embedding?: list<float>}
     *
     * @throws \Throwable
     */
    public function extractEmbedding(UploadedFile $photo): array
    {
        $process = new Process([
            (string) config('face_verification.python_binary'),
            (string) config('face_verification.script'),
            '--image',
            $photo->getPathname(),
            '--detector-model',
            (string) config('face_verification.detector_model'),
            '--recognition-model',
            (string) config('face_verification.recognition_model'),
        ]);
        $process->setTimeout(20);
        $process->run();

        $result = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful() || ! is_array($result)) {
            throw new UnexpectedValueException('Face recognition processing failed.');
        }

        if (($result['status'] ?? null) !== 'ok') {
            return ['status' => (string) ($result['status'] ?? 'processing_failed')];
        }

        $embedding = $result['embedding'] ?? null;
        if (! is_array($embedding) || count($embedding) !== 128) {
            throw new UnexpectedValueException('Face recognition returned an invalid embedding.');
        }

        foreach ($embedding as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                throw new UnexpectedValueException('Face recognition returned an invalid embedding.');
            }
        }

        return [
            'status' => 'ok',
            'embedding' => array_map(static fn ($value): float => (float) $value, $embedding),
        ];
    }

    /**
     * @param  list<float>  $registered
     * @param  list<float>  $candidate
     *
     * @throws \Throwable
     */
    public function cosineSimilarity(array $registered, array $candidate): float
    {
        if (count($registered) !== 128 || count($candidate) !== 128) {
            throw new UnexpectedValueException('Stored face template has an invalid dimension.');
        }

        $dot = 0.0;
        $registeredNorm = 0.0;
        $candidateNorm = 0.0;

        for ($index = 0; $index < 128; $index++) {
            $left = (float) $registered[$index];
            $right = (float) $candidate[$index];
            if (! is_finite($left) || ! is_finite($right)) {
                throw new UnexpectedValueException('Stored face template contains invalid values.');
            }

            $dot += $left * $right;
            $registeredNorm += $left * $left;
            $candidateNorm += $right * $right;
        }

        if ($registeredNorm === 0.0 || $candidateNorm === 0.0) {
            throw new UnexpectedValueException('Stored face template has zero magnitude.');
        }

        return $dot / (sqrt($registeredNorm) * sqrt($candidateNorm));
    }
}
