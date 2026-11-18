<?php

declare(strict_types=1);

/** Upload privado e validado para mídias entregues ao conector local. */
final class ManagedMedia
{
    /**
     * Resolve um caminho persistido para o arquivo correspondente no storage
     * desta instalação. Registros antigos podem conter caminhos absolutos de
     * outro sistema operacional; somente o nome seguro do arquivo é reaproveitado.
     */
    public static function resolveStoredPath(?string $storedPath, string $directoryName): ?string
    {
        if ($storedPath === null || trim($storedPath) === '' || preg_match('/^[a-z0-9-]{3,80}$/', $directoryName) !== 1) {
            return null;
        }

        $directory = realpath(APP_ROOT . '/storage/' . $directoryName);
        if (!is_string($directory)) {
            return null;
        }

        $direct = realpath($storedPath);
        if (is_string($direct) && self::isInsideDirectory($direct, $directory) && is_file($direct)) {
            return $direct;
        }

        $normalized = str_replace('\\', '/', trim($storedPath));
        $filename = basename($normalized);
        if ($filename === '' || $filename === '.' || $filename === '..'
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/', $filename) !== 1) {
            return null;
        }

        $candidate = realpath($directory . DIRECTORY_SEPARATOR . $filename);
        return is_string($candidate) && self::isInsideDirectory($candidate, $directory) && is_file($candidate)
            ? $candidate
            : null;
    }

    /**
     * @param array<string,mixed>|null $upload
     * @param array{receive?: string, invalid?: string, directory?: string, move?: string} $errorMessages
     */
    public static function stageImage(?array $upload, string $directoryName, string $label = 'imagem', array $errorMessages = []): ?string
    {
        if ($upload === null || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new LogicException($errorMessages['receive'] ?? ('Não foi possível receber a ' . $label . '. Escolha o arquivo novamente.'));
        }
        if (preg_match('/^[a-z0-9-]{3,80}$/', $directoryName) !== 1) {
            throw new RuntimeException('Invalid managed upload directory.');
        }
        $temporary = (string) ($upload['tmp_name'] ?? '');
        $size = (int) ($upload['size'] ?? 0);
        $details = $temporary !== '' && is_uploaded_file($temporary) ? @getimagesize($temporary) : false;
        $mime = $temporary !== '' && is_uploaded_file($temporary) ? (new finfo(FILEINFO_MIME_TYPE))->file($temporary) : false;
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $width = is_array($details) ? (int) ($details[0] ?? 0) : 0;
        $height = is_array($details) ? (int) ($details[1] ?? 0) : 0;
        if (!is_string($mime) || !isset($allowed[$mime]) || $size < 1 || $size > 5 * 1024 * 1024
            || $width < 1 || $height < 1 || $width > 8_000 || $height > 8_000 || $width * $height > 36_000_000) {
            throw new LogicException($errorMessages['invalid'] ?? 'Envie uma imagem JPG, PNG ou WEBP de até 5 MB e com dimensões válidas.');
        }
        $directory = APP_ROOT . '/storage/' . $directoryName;
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException($errorMessages['directory'] ?? 'Unable to create managed upload directory.');
        }
        $destination = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(24)) . '.' . $allowed[$mime];
        if (!move_uploaded_file($temporary, $destination)) {
            throw new RuntimeException($errorMessages['move'] ?? 'Unable to stage managed image.');
        }
        return $destination;
    }

    /** Stages an MCP-provided image under the same private image rules as panel uploads. */
    public static function stageImageBytes(string $bytes, string $directoryName): string
    {
        if (preg_match('/^[a-z0-9-]{3,80}$/', $directoryName) !== 1) {
            throw new InvalidArgumentException('Diretório de imagem inválido.');
        }
        $size = strlen($bytes);
        $details = $size > 0 && $size <= 5 * 1024 * 1024 ? @getimagesizefromstring($bytes) : false;
        $mime = $details !== false ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : false;
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $width = is_array($details) ? (int) ($details[0] ?? 0) : 0;
        $height = is_array($details) ? (int) ($details[1] ?? 0) : 0;
        if (!is_string($mime) || !isset($allowed[$mime]) || $width < 1 || $height < 1
            || $width > 8_000 || $height > 8_000 || $width * $height > 36_000_000) {
            throw new InvalidArgumentException('Envie uma imagem JPG, PNG ou WEBP de até 5 MB e com dimensões válidas.');
        }
        $directory = APP_ROOT . '/storage/' . $directoryName;
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o armazenamento da imagem.');
        }
        @chmod($directory, 02770);
        $destination = $directory . DIRECTORY_SEPARATOR . bin2hex(random_bytes(24)) . '.' . $allowed[$mime];
        if (file_put_contents($destination, $bytes, LOCK_EX) !== $size) {
            @unlink($destination);
            throw new RuntimeException('Não foi possível salvar a imagem.');
        }
        @chmod($destination, 0660);
        return $destination;
    }

    /**
     * Valida e converte um upload de áudio para a representação usada por
     * mensagens de voz do WhatsApp. O arquivo OGG/Opus final é criado uma única
     * vez durante o upload e pode ser reutilizado por todos os destinatários.
     *
     * @param array<string,mixed>|null $upload
     */
    public static function stageVoiceNote(?array $upload, string $directoryName = 'campaign-voice-note-uploads', string $label = 'áudio'): ?string
    {
        if ($upload === null || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new LogicException('Não foi possível receber o ' . $label . '. Escolha o arquivo novamente.');
        }
        if (preg_match('/^[a-z0-9-]{3,80}$/', $directoryName) !== 1) {
            throw new RuntimeException('Invalid managed upload directory.');
        }

        $temporary = (string) ($upload['tmp_name'] ?? '');
        $size = (int) ($upload['size'] ?? 0);
        $originalName = trim((string) ($upload['name'] ?? ''));
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $mime = $temporary !== '' && is_uploaded_file($temporary)
            ? (new finfo(FILEINFO_MIME_TYPE))->file($temporary)
            : false;
        $allowedExtensions = ['mp3', 'wav', 'm4a', 'mp4', 'aac', 'ogg', 'oga', 'opus'];
        $allowedMimes = [
            'audio/mpeg',
            'audio/wav',
            'audio/x-wav',
            'audio/wave',
            'audio/vnd.wave',
            'audio/mp4',
            'video/mp4',
            'audio/x-m4a',
            'audio/aac',
            'audio/x-aac',
            'audio/ogg',
            'application/ogg',
        ];
        if (!is_string($mime) || !in_array($mime, $allowedMimes, true)
            || !in_array($extension, $allowedExtensions, true)
            || $size < 1 || $size > 16 * 1024 * 1024) {
            throw new LogicException('Envie um áudio MP3, WAV, M4A, AAC ou OGG de até 16 MB.');
        }

        $directory = APP_ROOT . '/storage/' . $directoryName;
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create managed upload directory.');
        }
        // O app e o conector usam o mesmo volume com o grupo `grupizo` (GID 1000).
        // Preserve leitura somente para os dois serviços, sem tornar o áudio público.
        @chmod($directory, 02770);

        $identifier = bin2hex(random_bytes(24));
        $staged = $directory . DIRECTORY_SEPARATOR . '.' . $identifier . '.tmp.ogg';
        $destination = $directory . DIRECTORY_SEPARATOR . $identifier . '.ogg';
        $ffmpeg = trim((string) (getenv('FFMPEG_BINARY') ?: 'ffmpeg'));
        $command = [
            $ffmpeg,
            '-nostdin',
            '-hide_banner',
            '-loglevel',
            'error',
            '-y',
            '-i',
            $temporary,
            '-map',
            '0:a:0',
            '-vn',
            '-ac',
            '1',
            '-ar',
            '48000',
            '-c:a',
            'libopus',
            '-b:a',
            '32k',
            '-vbr',
            'on',
            '-application',
            'voip',
            '-f',
            'ogg',
            $staged,
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('O conversor de áudio não está disponível.');
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $conversionError = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $convertedSize = is_file($staged) ? (int) filesize($staged) : 0;
        $oggHeader = $convertedSize >= 4 ? @file_get_contents($staged, false, null, 0, min(65_536, $convertedSize)) : false;
        if ($exitCode !== 0 || $convertedSize < 1 || $convertedSize > 20 * 1024 * 1024
            || !is_string($oggHeader) || !str_starts_with($oggHeader, 'OggS') || !str_contains($oggHeader, 'OpusHead')) {
            @unlink($staged);
            throw new LogicException($conversionError === ''
                ? 'Não foi possível preparar este áudio como mensagem de voz.'
                : 'O arquivo enviado não contém um áudio compatível. Escolha outro arquivo.');
        }
        if (!rename($staged, $destination)) {
            @unlink($staged);
            throw new RuntimeException('Unable to stage managed voice note.');
        }
        @chmod($destination, 0660);
        return $destination;
    }

    /** Convert an MCP byte upload to the same private OGG/Opus voice-note format as panel uploads. */
    public static function stageVoiceNoteBytes(string $bytes, string $filename, string $directoryName = 'campaign-voice-note-uploads'): string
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
        $directory = APP_ROOT . '/storage/' . $directoryName;
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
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
            $ffmpeg = trim((string) (getenv('FFMPEG_BINARY') ?: 'ffmpeg'));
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

    private static function isInsideDirectory(string $file, string $directory): bool
    {
        $prefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($file, $prefix);
    }
}
