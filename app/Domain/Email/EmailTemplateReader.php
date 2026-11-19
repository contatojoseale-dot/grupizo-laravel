<?php

declare(strict_types=1);

namespace App\Domain\Email;

use Illuminate\Database\DatabaseManager;
use JsonException;

final class EmailTemplateReader
{
    public function __construct(private readonly DatabaseManager $database)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(string $query = '', string $category = '', string $status = ''): array
    {
        $templates = $this->database->connection()->table('email_templates');
        if ($category !== '') {
            $templates->where('category_key', $category);
        }
        if ($status === 'enabled' || $status === 'disabled') {
            $templates->where('is_enabled', $status === 'enabled');
        }
        $needle = mb_strtolower(trim($query), 'UTF-8');
        $results = [];
        foreach ($templates->orderBy('display_order')->orderBy('name')->get() as $record) {
            $row = (array) $record;
            if ($status === 'customized' && !$this->isCustomized($row)) {
                continue;
            }
            $haystack = implode(' ', [$row['name'], $row['description'], $row['subject'], $row['template_key']]);
            if ($needle === '' || str_contains(mb_strtolower($haystack, 'UTF-8'), $needle)) {
                $results[] = $row;
            }
        }

        return $results;
    }

    /** @return array<string, mixed>|null */
    public function find(string $key): ?array
    {
        $record = $this->database->connection()->table('email_templates')->where('template_key', $key)->first();
        if ($record === null) {
            return null;
        }
        $row = (array) $record;
        $row['variables'] = self::decodeVariables((string) $row['variables_json']);
        $row['is_customized'] = $this->isCustomized($row);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function revisions(string $key, int $limit = 8): array
    {
        $rows = $this->database->connection()->table('email_template_revisions as revisions')
            ->leftJoin('users as editors', 'editors.id', '=', 'revisions.changed_by_admin_id')
            ->where('revisions.template_key', $key)
            ->orderByDesc('revisions.created_at')
            ->orderByDesc('revisions.id')
            ->limit(max(1, min(30, $limit)))
            ->get(['revisions.*', 'editors.first_name as editor_first_name', 'editors.last_name as editor_last_name']);

        $results = [];
        foreach ($rows as $record) {
            $row = (array) $record;
            $name = trim(($row['editor_first_name'] ?? '') . ' ' . ($row['editor_last_name'] ?? ''));
            unset($row['editor_first_name'], $row['editor_last_name']);
            $row['admin_name'] = $name !== '' ? $name : null;

            $results[] = $row;
        }

        return $results;
    }

    /** @param array<string, mixed> $row */
    private function isCustomized(array $row): bool
    {
        return (string) $row['default_subject'] !== (string) $row['subject']
            || (string) $row['default_body_text'] !== (string) $row['body_text']
            || (string) ($row['content_mode'] ?? 'text') !== 'text'
            || trim((string) ($row['html_content'] ?? '')) !== trim((string) ($row['default_html_content'] ?? ''));
    }

    /** @return list<string> */
    public static function decodeVariables(string $json): array
    {
        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
