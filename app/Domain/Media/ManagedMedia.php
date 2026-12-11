<?php

declare(strict_types=1);

namespace App\Domain\Media;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use finfo;

/**
 * Validates and stages private uploaded images outside public/ using real MIME and pixel bounds checks.
 */
final class ManagedMedia
{
    private const ALLOWED_IMAGES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    private const MAX_IMAGE_DIMENSION = 8_000;
    private const MAX_IMAGE_PIXELS = 36_000_000;

    public function resolveStoredPath(?string $storedPath, string $directoryName): ?string
    {
        if ($storedPath === null || trim($storedPath) === '' || preg_match('/^[a-z0-9-]{3,80}$/', $directoryName) !== 1) {
            return null;
        }

        $directory = realpath($this->directoryPath($directoryName));
        if (!is_string($directory)) {
            return null;
        }

        $direct = realpath($storedPath);
        if (is_string($direct) && $this->isInsideDirectory($direct, $directory) && is_file($direct)) {
            return $direct;
        }

        $normalized = str_replace('\\', '/', trim($storedPath));
        $filename = basename($normalized);
        if (
            $filename === ''
            || $filename === '.'
            || $filename === '..'
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/', $filename) !== 1
        ) {
            return null;
        }

        $candidate = realpath($directory . DIRECTORY_SEPARATOR . $filename);

        return is_string($candidate) && $this->isInsideDirectory($candidate, $directory) && is_file($candidate)
            ? $candidate
            : null;
    }

    /**
     * @param array{receive?: string, invalid?: string, directory?: string, move?: string} $errorMessages
     */
    public function stageUploadedImage(
        ?UploadedFile $upload,
        string $directoryName,
        string $label = 'imagem',
        array $errorMessages = [],
    ): ?string {
        if ($upload === null) {
            return null;
        }

        if (!$upload->isValid()) {
            if ($upload->getError() === UPLOAD_ERR_NO_FILE) {
                return null;
            }

            throw new LogicException(
                $errorMessages['receive'] ?? ('Não foi possível receber a ' . $label . '. Escolha o arquivo novamente.')
            );
        }

        if (preg_match('/^[a-z0-9-]{3,80}$/', $directoryName) !== 1) {
            throw new RuntimeException('Invalid managed upload directory.');
        }

        $realPath = $upload->getRealPath();
        $bytes = is_string($realPath) && is_file($realPath) ? file_get_contents($realPath) : false;
        if (!is_string($bytes)) {
            throw new LogicException(
                $errorMessages['receive'] ?? ('Não foi possível receber a ' . $label . '. Escolha o arquivo novamente.')
            );
        }

        try {
            return $this->stageImageBytes($bytes, $directoryName);
        } catch (InvalidArgumentException) {
            throw new LogicException(
                $errorMessages['invalid'] ?? 'Envie uma imagem JPG, PNG ou WEBP de até 5 MB e com dimensões válidas.'
            );
        }
    }

    public function stageImageBytes(string $bytes, string $directoryName): string
    {
        if (preg_match('/^[a-z0-9-]{3,80}$/', $directoryName) !== 1) {
            throw new InvalidArgumentException('Diretório de imagem inválido.');
        }

        $size = strlen($bytes);
        $details = $size > 0 && $size <= self::MAX_IMAGE_BYTES ? @getimagesizefromstring($bytes) : false;
        $mime = $details !== false ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : false;
        $width = is_array($details) ? (int) $details[0] : 0;
        $height = is_array($details) ? (int) $details[1] : 0;

        if (
            !is_string($mime)
            || !isset(self::ALLOWED_IMAGES[$mime])
            || $width < 1
            || $height < 1
            || $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || ($width * $height) > self::MAX_IMAGE_PIXELS
        ) {
            throw new InvalidArgumentException('Envie uma imagem JPG, PNG ou WEBP de até 5 MB e com dimensões válidas.');
        }

        $directory = $this->directoryPath($directoryName);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento da imagem.');
        }
        @chmod($directory, 02770);

        $destination = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(24)) . '.' . self::ALLOWED_IMAGES[$mime];
        if (file_put_contents($destination, $bytes, LOCK_EX) !== $size) {
            @unlink($destination);
            throw new RuntimeException('Não foi possível salvar a imagem.');
        }
        @chmod($destination, 0660);
        $resolved = realpath($destination);

        return is_string($resolved) ? $resolved : $destination;
    }

    /**
     * Mensagem de voz enviada por formulário (antes ManagedMedia::stageVoiceNote do original): sem arquivo devolve
     * null; arquivo com falha no envio ou fora do formato vira LogicException com a mensagem para o usuário.
     */
    public function stageUploadedVoiceNote(?UploadedFile $upload, string $label, string $directoryName = 'campaign-voice-note-uploads'): ?string
    {
        if ($upload === null || $upload->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $realPath = $upload->isValid() ? $upload->getRealPath() : false;
        $bytes = is_string($realPath) && is_file($realPath) ? file_get_contents($realPath) : false;
        if (!is_string($bytes)) {
            throw new LogicException('Não foi possível receber o ' . $label . '. Escolha o arquivo novamente.');
        }
        $extension = strtolower(pathinfo($upload->getClientOriginalName(), PATHINFO_EXTENSION));
        try {
            return $this->stageVoiceNoteBytes($bytes, 'audio.' . (preg_match('/^[a-z0-9]{1,8}$/D', $extension) === 1 ? $extension : 'bin'), $directoryName);
        } catch (InvalidArgumentException $exception) {
            throw new LogicException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Converte um áudio recebido (MP3, WAV, M4A, AAC ou OGG de até 16 MB) em mensagem de voz Opus/OGG com o ffmpeg e
     * guarda no armazenamento privado (antes ManagedMedia::stageVoiceNoteBytes do original).
     */
    public function stageVoiceNoteBytes(string $bytes, string $filename, string $directoryName = 'campaign-voice-note-uploads'): string
    {
        if (preg_match('/^[a-z0-9-]{3,80}$/D', $directoryName) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/D', $filename) !== 1) {
            throw new InvalidArgumentException('Nome do arquivo de áudio inválido.');
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $allowedByExtension = [
            'mp3' => ['audio/mpeg'],
            'wav' => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'],
            'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
            'mp4' => ['audio/mp4', 'video/mp4'],
            'aac' => ['audio/aac', 'audio/x-aac'],
            'ogg' => ['audio/ogg', 'application/ogg'],
            'oga' => ['audio/ogg', 'application/ogg'],
            'opus' => ['audio/ogg', 'application/ogg'],
        ];
        $size = strlen($bytes);
        $mime = $size > 0 && $size <= 16 * 1024 * 1024 ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : false;
        if (!isset($allowedByExtension[$extension]) || !is_string($mime)
            || !in_array($mime, $allowedByExtension[$extension], true)) {
            throw new InvalidArgumentException('Envie um áudio MP3, WAV, M4A, AAC ou OGG de até 16 MB.');
        }
        $directory = $this->directoryPath($directoryName);
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento do áudio.');
        }
        @chmod($directory, 02770);
        $identifier = bin2hex(random_bytes(24));
        $input = $directory . DIRECTORY_SEPARATOR . '.' . $identifier . '.input.' . $extension;
        $staged = $directory . DIRECTORY_SEPARATOR . '.' . $identifier . '.tmp.ogg';
        $destination = $directory . DIRECTORY_SEPARATOR . $identifier . '.ogg';
        try {
            if (file_put_contents($input, $bytes, LOCK_EX) !== $size) {
                throw new RuntimeException('Não foi possível salvar o áudio temporário.');
            }
            @chmod($input, 0660);
            $ffmpeg = trim((string) config('grupizo.media.ffmpeg_binary', 'ffmpeg'));
            $command = [$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $input,
                '-map', '0:a:0', '-vn', '-ac', '1', '-ar', '48000', '-c:a', 'libopus', '-b:a', '32k',
                '-vbr', 'on', '-application', 'voip', '-f', 'ogg', $staged];
            $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('O conversor de áudio não está disponível.');
            }
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $convertedSize = is_file($staged) ? (int) filesize($staged) : 0;
            $header = $convertedSize >= 4 ? @file_get_contents($staged, false, null, 0, min(65_536, $convertedSize)) : false;
            if ($exitCode !== 0 || $convertedSize < 1 || $convertedSize > 20 * 1024 * 1024
                || !is_string($header) || !str_starts_with($header, 'OggS') || !str_contains($header, 'OpusHead')) {
                throw new InvalidArgumentException('O arquivo não contém uma mensagem de voz compatível.');
            }
            if (!rename($staged, $destination)) {
                throw new RuntimeException('Não foi possível salvar a mensagem de voz.');
            }
            @chmod($destination, 0660);

            return $destination;
        } finally {
            @unlink($input);
            @unlink($staged);
        }
    }

    public function directoryPath(string $directoryName): string
    {
        $root = rtrim((string) config('grupizo.media.storage_root', storage_path('app/managed-media')), '/\\');

        return $root . DIRECTORY_SEPARATOR . $directoryName;
    }

    private function isInsideDirectory(string $file, string $directory): bool
    {
        $prefix = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR;

        return PHP_OS_FAMILY === 'Windows'
            ? strncasecmp($file, $prefix, strlen($prefix)) === 0
            : str_starts_with($file, $prefix);
    }
}
