<?php

declare(strict_types=1);

namespace App\Domain\Media;

use finfo;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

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
