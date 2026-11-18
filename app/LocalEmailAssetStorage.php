<?php

declare(strict_types=1);

final class LocalEmailAssetStorage implements EmailAssetStorageInterface
{
    public function storeUploaded(string $temporaryPath, string $storedName): string
    {
        $absolute = $this->absolutePath($storedName);
        if (!@move_uploaded_file($temporaryPath, $absolute)) {
            throw new RuntimeException('Não foi possível armazenar a imagem.');
        }
        @chmod($absolute, 0640);
        return 'email-assets/' . $storedName;
    }

    public function delete(string $storedName): void
    {
        $path = $this->absolutePath($storedName);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function absolutePath(string $storedName): string
    {
        return $this->directory() . DIRECTORY_SEPARATOR . basename($storedName);
    }

    public function publicUrl(string $storedName): string
    {
        return rtrim(Config::appUrl(), '/') . '/email-asset.php?file=' . rawurlencode($storedName);
    }

    private function directory(): string
    {
        $directory = APP_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'email-assets';
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('O storage de imagens de e-mail não está disponível.');
        }
        return $directory;
    }
}
