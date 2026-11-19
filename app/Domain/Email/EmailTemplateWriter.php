<?php

declare(strict_types=1);

namespace App\Domain\Email;

use App\Domain\Accounts\InstallationAdministration;
use App\Domain\Security\AuditLogger;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

final class EmailTemplateWriter
{
    public function __construct(
        private readonly InstallationAdministration $administration,
        private readonly EmailTemplateContent $content,
        private readonly AuditLogger $audit,
    ) {
    }

    public function save(int $actor, string $key, string $operationKey, string $subject, string $mode, string $text, string $html, bool $enabled): void
    {
        $this->write($actor, $key, $operationKey, 'installation.email_template.updated', [
            'subject' => $subject, 'mode' => $mode, 'text' => $text, 'html' => $html, 'enabled' => $enabled,
        ]);
    }

    public function restoreDefault(int $actor, string $key, string $operationKey): void
    {
        $this->write($actor, $key, $operationKey, 'installation.email_template.restored');
    }

    public function restoreRevision(int $actor, string $key, int $revisionId, string $operationKey): void
    {
        if ($revisionId < 1) {
            throw new LogicException(__('email_templates.errors.revision_missing'));
        }
        $this->write($actor, $key, $operationKey, 'installation.email_template.revision_restored', revisionId: $revisionId);
    }

    /** @param array{subject: string, mode: string, text: string, html: string, enabled: bool}|null $draft */
    private function write(int $actor, string $key, string $operationKey, string $event, ?array $draft = null, ?int $revisionId = null): void
    {
        if (!$this->administration->isAdministrator($actor)) {
            throw new LogicException('installation_administrator_required');
        }
        if (preg_match('/^[a-f0-9]{32,64}$/D', $operationKey) !== 1) {
            throw new LogicException('invalid_idempotency_key');
        }

        $db = DB::connection();
        $db->transaction(function () use ($db, $actor, $key, $operationKey, $event, $draft, $revisionId): void {
            if ($db->table('installation_configuration_writes')->insertOrIgnore([
                'user_id' => $actor,
                'operation_key' => $operationKey,
            ]) !== 1) {
                throw new LogicException(__('email_templates.errors.duplicate_write'));
            }

            $current = $db->table('email_templates')->where('template_key', $key)->lockForUpdate()->first();
            if ($current === null) {
                throw new LogicException(__('email_templates.errors.template_missing'));
            }

            $desired = $draft ?? $this->restoreValues($db, $current, $key, $revisionId);
            $validated = $this->content->validate(
                $desired['subject'],
                $desired['mode'],
                $desired['text'],
                $desired['html'],
                EmailTemplateReader::decodeVariables((string) $current->variables_json),
            );
            $enabled = (bool) $current->is_required || $desired['enabled'];
            $db->table('email_template_revisions')->insert([
                'template_key' => $key,
                'subject' => $current->subject,
                'content_mode' => $current->content_mode,
                'body_text' => $current->body_text,
                'html_content' => $current->html_content,
                'is_enabled' => $current->is_enabled,
                'changed_by_admin_id' => $actor,
            ]);
            $db->table('email_templates')->where('template_key', $key)->update([
                'subject' => $validated['subject'],
                'content_mode' => $validated['mode'],
                'body_text' => $validated['text'],
                'html_content' => $validated['html'] !== '' ? $validated['html'] : null,
                'is_enabled' => $enabled,
                'updated_by_admin_id' => $actor,
                'updated_at' => now(),
            ]);
            $this->audit->recordStrict($event, $actor, [
                'resource_type' => 'email_template',
                'resource_id' => $key,
                'revision_id' => $revisionId,
                'subject_changed' => (string) $current->subject !== $validated['subject'],
                'body_changed' => (string) $current->body_text !== $validated['text'],
                'html_changed' => (string) $current->html_content !== $validated['html'],
                'mode_before' => (string) $current->content_mode,
                'mode_after' => $validated['mode'],
                'enabled_before' => (bool) $current->is_enabled,
                'enabled_after' => $enabled,
            ]);
        });
    }

    /** @return array{subject: string, mode: string, text: string, html: string, enabled: bool} */
    private function restoreValues(Connection $db, stdClass $current, string $key, ?int $revisionId): array
    {
        if ($revisionId === null) {
            return [
                'subject' => (string) $current->default_subject,
                'mode' => 'text',
                'text' => (string) $current->default_body_text,
                'html' => (string) $current->default_html_content,
                'enabled' => (bool) $current->is_enabled,
            ];
        }

        $revision = $db->table('email_template_revisions')->where('template_key', $key)->where('id', $revisionId)->first();
        if ($revision === null) {
            throw new LogicException(__('email_templates.errors.revision_missing'));
        }

        return [
            'subject' => (string) $revision->subject,
            'mode' => (string) $revision->content_mode,
            'text' => (string) $revision->body_text,
            'html' => (string) $revision->html_content,
            'enabled' => (bool) $revision->is_enabled,
        ];
    }
}
