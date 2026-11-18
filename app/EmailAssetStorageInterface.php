<?php

declare(strict_types=1);

interface EmailAssetStorageInterface
{
    public function storeUploaded(string $temporaryPath, string $storedName): string;
    public function delete(string $storedName): void;
    public function absolutePath(string $storedName): string;
    public function publicUrl(string $storedName): string;
}
