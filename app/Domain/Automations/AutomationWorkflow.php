<?php

declare(strict_types=1);

namespace App\Domain\Automations;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use LogicException;
use Throwable;

/** Valida e normaliza o contrato JSON independente da interface visual. */
final class AutomationWorkflow
{
    /** @return array<string,mixed> */
    public function decode(string $json, bool $publishing = false): array
    {
        if (strlen($json) > 262_144) {
            throw new LogicException('A automação ultrapassou o limite de tamanho permitido.');
        }
        try {
            $workflow = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LogicException('A estrutura da automação está inválida.');
        }
        if (!is_array($workflow)) {
            throw new LogicException('A estrutura da automação está inválida.');
        }
        return $this->normalize($workflow, $publishing);
    }

    /**
     * @param array<string,mixed> $workflow
     * @return array<mixed>
     */
    public function normalize(array $workflow, bool $publishing = false): array
    {
        $nodes = $workflow['nodes'] ?? null;
        $edges = $workflow['edges'] ?? null;
        if (!is_array($nodes) || !array_is_list($nodes) || !is_array($edges) || !array_is_list($edges) || count($nodes) < 1 || count($nodes) > 100 || count($edges) > 180) {
            throw new LogicException('Use entre 1 e 100 etapas válidas nesta automação.');
        }

        $catalog = app(AutomationCatalog::class)->nodes();
        $normalizedNodes = [];
        $nodeIds = [];
        $nodeTypes = [];
        $triggerCount = 0;
        foreach ($nodes as $nodeIndex => $node) {
            if (!is_array($node)) {
                throw new LogicException('Uma das etapas está inválida.');
            }
            $id = is_string($node['id'] ?? null) ? $node['id'] : '';
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';
            $name = trim((string) ($node['name'] ?? ($catalog[$type]['label'] ?? 'Etapa')));
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            $settings = $this->normalizeNodeSettings(is_array($node['settings'] ?? null) ? $node['settings'] : []);
            $rawPosition = is_array($node['position'] ?? null) ? $node['position'] : [];
            $position = [
                'x' => max(-100_000, min(100_000, (int) ($rawPosition['x'] ?? (120 + ($nodeIndex * 300))))),
                'y' => max(-100_000, min(100_000, (int) ($rawPosition['y'] ?? 180))),
            ];
            $disabled = ($node['disabled'] ?? false) === true;
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/', $id) !== 1 || isset($nodeIds[$id]) || !isset($catalog[$type])) {
                throw new LogicException('Uma das etapas possui um identificador ou tipo inválido.');
            }
            if ($publishing && ($catalog[$type]['executable'] ?? false) !== true) {
                throw new LogicException('A etapa "' . (string) $catalog[$type]['label'] . '" ainda não está disponível para publicação.');
            }
            if (($catalog[$type]['trigger'] ?? false) === true) {
                $triggerCount++;
            }
            if ($type === 'trigger.schedule') {
                $config['cron'] = $this->scheduleCron($config);
            }
            if ($publishing) {
                $this->assertPublishableConfig($type, $config);
            }
            if (mb_strlen($name) < 1 || mb_strlen($name) > 120 || $this->containsUnsafeValue($config)) {
                throw new LogicException('Revise o nome e as configurações das etapas.');
            }
            $this->assertExpressionStructures($config);
            $nodeIds[$id] = true;
            $nodeTypes[$id] = $type;
            $normalizedNodes[] = ['id' => $id, 'type' => $type, 'name' => $name, 'config' => $config, 'settings' => $settings, 'position' => $position, 'disabled' => $disabled];
        }
        if ($publishing) {
            foreach ($normalizedNodes as $normalizedNode) {
                $this->assertExpressionNodeReferences((array) $normalizedNode['config'], $nodeIds, (string) $normalizedNode['id']);
            }
        }
        if ($triggerCount !== 1 || ($catalog[$normalizedNodes[0]['type']]['trigger'] ?? false) !== true) {
            throw new LogicException('A automação precisa começar com exatamente um gatilho.');
        }
        if ($publishing) {
            $triggerType = (string) $normalizedNodes[0]['type'];
            $responseNodes = array_values(array_filter($normalizedNodes, fn (array $node): bool => $node['type'] === 'webhook.respond'));
            if ($responseNodes !== [] && $triggerType !== 'trigger.webhook') {
                throw new LogicException('O node Responder ao Webhook só pode ser usado depois de um gatilho Webhook recebido.');
            }
            $responseMode = (string) ($normalizedNodes[0]['config']['response_mode'] ?? 'immediate');
            if ($triggerType === 'trigger.webhook' && $responseMode === 'response_node' && $responseNodes === []) {
                throw new LogicException('Adicione o node Responder ao Webhook antes de publicar este fluxo.');
            }
        }

        $normalizedEdges = [];
        $seenEdges = [];
        $seenTargetPorts = [];
        $adjacency = [];
        foreach ($edges as $edge) {
            if (!is_array($edge)) {
                throw new LogicException('Uma conexão entre etapas está inválida.');
            }
            $source = is_string($edge['source'] ?? null) ? $edge['source'] : '';
            $target = is_string($edge['target'] ?? null) ? $edge['target'] : '';
            $branch = is_string($edge['branch'] ?? null) ? $edge['branch'] : 'default';
            if (!isset($nodeIds[$source], $nodeIds[$target]) || $source === $target || preg_match('/^(?:default|true|false|loop|done|error|case_[1-5])$/', $branch) !== 1) {
                throw new LogicException('Uma conexão entre etapas está inválida.');
            }
            $sourceType = $nodeTypes[$source];
            $binarySourceTypes = ['logic.if', 'contact.exists', 'community.member', 'community.is_admin', 'whatsapp.connected'];
            $allowedBranches = in_array($sourceType, $binarySourceTypes, true)
                ? ['true', 'false', 'error']
                : ($sourceType === 'logic.switch'
                    ? ['default', 'case_1', 'case_2', 'case_3', 'case_4', 'case_5', 'error']
                    : ($sourceType === 'logic.loop' ? ['default', 'loop', 'done', 'error'] : ['default', 'error']));
            if ($publishing && $sourceType === 'logic.stop') {
                throw new LogicException('A etapa Encerrar automação não pode possuir uma saída conectada.');
            }
            if (!in_array($branch, $allowedBranches, true)) {
                throw new LogicException('Uma rota não corresponde ao tipo da etapa de origem.');
            }
            $targetType = $nodeTypes[$target];
            $targetPort = null;
            if ($targetType === 'data.merge') {
                $candidate = is_string($edge['target_port'] ?? null) ? $edge['target_port'] : '';
                if ($candidate === '') {
                    $candidate = !isset($seenTargetPorts[$target . '|input_1']) ? 'input_1' : 'input_2';
                }
                if (!in_array($candidate, ['input_1', 'input_2'], true)) {
                    throw new LogicException('Conecte o Merge usando Input 1 ou Input 2.');
                }
                $targetPort = $candidate;
            } elseif (isset($edge['target_port']) && !in_array($edge['target_port'], [null, '', 'input'], true)) {
                throw new LogicException('Esta etapa possui somente uma entrada.');
            }
            $targetKey = $target . '|' . ($targetPort ?? 'input');
            if (isset($seenTargetPorts[$targetKey])) {
                throw new LogicException($targetType === 'data.merge' ? 'Cada entrada do Merge aceita somente uma conexão.' : 'Esta etapa já possui uma conexão de entrada.');
            }
            $seenTargetPorts[$targetKey] = true;
            $key = $source . '|' . $branch . '|' . $target . '|' . ($targetPort ?? 'input');
            if (isset($seenEdges[$key])) {
                throw new LogicException('Esta conexão já existe no workflow.');
            }
            $seenEdges[$key] = true;
            $adjacency[$source][] = $target;
            $normalizedEdge = compact('source', 'target', 'branch');
            if ($targetPort !== null) {
                $normalizedEdge['target_port'] = $targetPort;
            }
            $normalizedEdges[] = $normalizedEdge;
        }
        if ($publishing) {
            foreach ($normalizedNodes as $normalizedNode) {
                if ($normalizedNode['type'] !== 'data.merge') {
                    continue;
                }
                $mergeId = (string) $normalizedNode['id'];
                if (!isset($seenTargetPorts[$mergeId . '|input_1'], $seenTargetPorts[$mergeId . '|input_2'])) {
                    throw new LogicException('Conecte o Input 1 e o Input 2 da etapa Merge.');
                }
            }
            $visited = [];
            $this->assertAcyclic($normalizedNodes[0]['id'], $adjacency, [], $visited);
            // O rascunho pode conter nodes ainda soltos durante a montagem. A
            // publicação, porém, nunca aceita controles que não serão executados.
            $reachable = $this->reachableFrom($normalizedNodes[0]['id'], $adjacency);
            if (count($reachable) !== count($normalizedNodes)) {
                throw new LogicException('Conecte todas as etapas ao fluxo antes de publicar.');
            }
        }

        return ['schemaVersion' => AutomationCatalog::SCHEMA_VERSION, 'nodes' => $normalizedNodes, 'edges' => $normalizedEdges];
    }

    /** @param array<string,mixed> $value */
    private function containsUnsafeValue(array $value, int $depth = 0): bool
    {
        if ($depth > 8 || count($value) > 100) {
            return true;
        }
        foreach ($value as $item) {
            if (is_array($item) && $this->containsUnsafeValue($item, $depth + 1)) {
                return true;
            }
            if (is_object($item) || is_resource($item) || (is_string($item) && (strlen($item) > 32_000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $item) === 1))) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $config */
    private function assertPublishableConfig(string $type, array $config): void
    {
        if ($type === 'trigger.webhook') {
            if (!in_array(strtoupper((string) ($config['method'] ?? 'POST')), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                throw new LogicException('Escolha um método HTTP válido para o webhook.');
            }
            if (!in_array((string) ($config['response_mode'] ?? 'immediate'), ['immediate', 'after_workflow', 'response_node'], true)) {
                throw new LogicException('Escolha quando o webhook deve responder.');
            }
            $timeout = (int) ($config['response_timeout'] ?? 10);
            if ($timeout < 2 || $timeout > 30) {
                throw new LogicException('O tempo de resposta do webhook deve ficar entre 2 e 30 segundos.');
            }
        }
        if ($type === 'webhook.respond') {
            $statusCode = (int) ($config['status_code'] ?? 200);
            $contentType = (string) ($config['content_type'] ?? 'application/json');
            if ($statusCode < 200 || $statusCode > 599 || !in_array($contentType, ['application/json', 'text/plain'], true)) {
                throw new LogicException('Revise o código e o tipo de conteúdo da resposta do webhook.');
            }
            $headers = is_array($config['headers'] ?? null) ? $config['headers'] : [];
            foreach ($headers as $name => $value) {
                if (!is_string($name) || preg_match('/^(?:x-[a-z0-9-]+|cache-control|content-language)$/i', $name) !== 1
                    || (!is_scalar($value) && $value !== null) || preg_match('/[\r\n]/', (string) $value) === 1) {
                    throw new LogicException('Use apenas um cabeçalho X-*, Cache-Control ou Content-Language válido.');
                }
            }
        }
        if ($type === 'trigger.schedule') {
            $timezone = new DateTimeZone((string) ($config['timezone'] ?? 'America/Sao_Paulo'));
            app(AutomationSchedule::class)->matches((string) ($config['cron'] ?? ''), new DateTimeImmutable('now', $timezone));
        }
        if (in_array($type, ['trigger.community_member_joined', 'trigger.community_member_left'], true) && isset($config['monitor'])) {
            $monitor = (string) ($config['monitor'] ?? 'specific_community');
            if (!in_array($monitor, ['specific_group', 'specific_community', 'specific_campaign', 'all_groups', 'all_communities'], true)) {
                throw new LogicException('Escolha o que este gatilho deve monitorar.');
            }
            if ($monitor === 'specific_campaign' && (int) ($config['campaign_id'] ?? 0) < 1) {
                throw new LogicException('Escolha a campanha que deve ser monitorada.');
            }
            if (in_array($monitor, ['specific_group', 'specific_community'], true) && !$this->configured($config['target_id'] ?? null)) {
                throw new LogicException('Escolha o Grupo ou a Comunidade que deve ser monitorado.');
            }
        }
        if (in_array($type, ['whatsapp.send', 'whatsapp.send_group', 'whatsapp.send_community'], true)) {
            $targetKey = match ($type) {
                'whatsapp.send_group' => 'group_id',
                'whatsapp.send_community' => 'community_id',
                default => 'recipient',
            };
            $messageType = (string) ($config['message_type'] ?? 'text');
            if (!in_array($messageType, ['text', 'image', 'video', 'audio', 'document'], true)) {
                throw new LogicException('Escolha um tipo de mensagem compatível com o WhatsApp.');
            }
            $contentKey = $messageType === 'text' ? 'message' : 'media';
            if (!$this->configured($config[$targetKey] ?? null) || !$this->configured($config[$contentKey] ?? null)) {
                throw new LogicException('Configure o destino e o conteúdo da etapa do WhatsApp.');
            }
        }
        if (($type === 'tag.add' || $type === 'tag.remove') && !$this->configured($config['tag'] ?? null)) {
            throw new LogicException('Configure a tag usada pela automação.');
        }
        if ($type === 'logic.deduplicate' && !$this->configured($config['key'] ?? null)) {
            throw new LogicException('Configure a chave de deduplicação.');
        }
        if ($type === 'logic.switch') {
            $cases = is_array($config['cases'] ?? null) ? $config['cases'] : [];
            if ($cases === [] || count($cases) > 5) {
                throw new LogicException('Configure de um a cinco caminhos na etapa de escolha.');
            }
            foreach ($cases as $case) {
                if (!is_array($case) || !$this->configured($case['value'] ?? null)) {
                    throw new LogicException('Todos os caminhos da etapa de escolha precisam de um valor.');
                }
            }
        }
        if (($type === 'logic.wait_until' || ($type === 'logic.wait' && ($config['mode'] ?? 'duration') === 'until')) && !$this->configured($config['datetime'] ?? null)) {
            throw new LogicException('Configure quando a automação deve continuar.');
        }
        if ($type === 'logic.rate_limit' && (int) ($config['interval'] ?? $config['interval_seconds'] ?? 0) < 1) {
            throw new LogicException('Configure um intervalo válido para controlar a velocidade.');
        }
        if (in_array($type, ['data.set_variable', 'data.format_phone', 'data.format_text', 'data.format_date', 'data.format_number', 'data.math', 'data.json_parse'], true)
            && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', (string) ($config['output'] ?? '')) !== 1) {
            throw new LogicException('Defina um nome de variável válido para a saída da etapa.');
        }
        if (in_array($type, ['community.member', 'community.is_admin'], true)) {
            $targetKey = ($config['target_type'] ?? 'community') === 'group' ? 'group_id' : 'community_id';
            if (!$this->configured($config[$targetKey] ?? null) || !$this->configured($config['participant'] ?? null)) {
                throw new LogicException('Configure o destino e a pessoa que serão verificados.');
            }
        }
        if ($type === 'community.list_members') {
            $targetKey = ($config['target_type'] ?? 'community') === 'group' ? 'group_id' : 'community_id';
            if (!$this->configured($config[$targetKey] ?? null)) {
                throw new LogicException('Configure o Grupo ou a Comunidade que será consultado.');
            }
        }
        if ($type === 'http.request' || $type === 'webhook.send') {
            $rawUrl = $config['url'] ?? '';
            $url = $this->isExpression($rawUrl) ? true : filter_var((string) $rawUrl, FILTER_VALIDATE_URL);
            if ($url !== true && (!is_string($url) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http','https'], true))) {
                throw new LogicException('Configure uma URL HTTP ou HTTPS válida.');
            }
        }
        if ($type === 'google.sheets_add_row') {
            $spreadsheetId = $config['spreadsheet_id'] ?? '';
            if ((!$this->isExpression($spreadsheetId) && preg_match('/^[A-Za-z0-9_-]{20,200}$/', trim((string) $spreadsheetId)) !== 1)
                || !$this->configured($config['range'] ?? null)) {
                throw new LogicException('Configure a planilha e o intervalo do Google Sheets.');
            }
            $mapping = is_array($config['column_mapping'] ?? null) ? $config['column_mapping'] : [];
            if ($mapping === [] && !$this->isExpression($config['values_json'] ?? null)) {
                try {
                    $values = json_decode((string) ($config['values_json'] ?? ''), true, 12, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new LogicException('Informe os valores do Google Sheets como uma lista JSON válida.');
                }
                if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > 100) {
                    throw new LogicException('Informe de um a cem valores para a linha do Google Sheets.');
                }
            }
        }
        // As duas coleções do Merge são definidas pelas entradas físicas do
        // canvas e validadas junto às conexões, não por campos escondidos.
        if ($type === 'google.calendar_create_event') {
            if (!$this->configured($config['summary'] ?? null) || !$this->configured($config['start'] ?? null)
                || !$this->configured($config['end'] ?? null)) {
                throw new LogicException('Configure título, início e término do evento do Google Calendar.');
            }
            $startValue = $this->isExpression($config['start']) ? null : (string) $config['start'];
            $endValue = $this->isExpression($config['end']) ? null : (string) $config['end'];
            if ($startValue !== null && $endValue !== null && !str_contains($startValue, '{{') && !str_contains($endValue, '{{')) {
                try {
                    $timezone = new DateTimeZone((string) ($config['timezone'] ?? 'America/Sao_Paulo'));
                    $start = new DateTimeImmutable($startValue, $timezone);
                    $end = new DateTimeImmutable($endValue, $timezone);
                } catch (Throwable) {
                    throw new LogicException('As datas do evento do Google Calendar são inválidas.');
                }
                if ($end <= $start) {
                    throw new LogicException('O evento do Google Calendar precisa terminar depois de começar.');
                }
            }
        }
    }

    private function configured(mixed $value): bool
    {
        if ($this->isExpression($value)) {
            return true;
        }
        return is_scalar($value) && trim((string) $value) !== '';
    }

    /**
     * @param array<string,mixed> $settings
     * @return array<mixed>
     */
    private function normalizeNodeSettings(array $settings): array
    {
        $notes = trim((string) ($settings['notes'] ?? ''));
        if (mb_strlen($notes) > 2_000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $notes) === 1) {
            throw new LogicException('As observações de uma etapa são inválidas.');
        }
        $timeout = $settings['timeout'] ?? null;
        return [
            'retryOnFail' => ($settings['retryOnFail'] ?? false) === true,
            'continueOnError' => ($settings['continueOnError'] ?? false) === true,
            'timeout' => $timeout === null || $timeout === '' ? null : max(1, min(3_600, (int) $timeout)),
            'maxAttempts' => max(2, min(10, (int) ($settings['maxAttempts'] ?? 3))),
            'retryDelaySeconds' => max(1, min(3_600, (int) ($settings['retryDelaySeconds'] ?? 2))),
            'notes' => $notes,
        ];
    }

    /** @param array<string,mixed> $config */
    private function scheduleCron(array $config): string
    {
        $frequency = (string) ($config['frequency'] ?? 'custom');
        if ($frequency === 'custom') {
            return trim((string) ($config['cron'] ?? '0 8 * * *'));
        }
        $interval = max(1, (int) ($config['interval'] ?? 1));
        if ($frequency === 'minutes') {
            return '*/' . min(59, $interval) . ' * * * *';
        }
        if ($frequency === 'hours') {
            return '0 */' . min(23, $interval) . ' * * *';
        }
        $time = (string) ($config['time'] ?? '08:00');
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $match) !== 1 || (int) $match[1] > 23 || (int) $match[2] > 59) {
            throw new LogicException('Escolha um horário válido para a agenda.');
        }
        $minute = (int) $match[2];
        $hour = (int) $match[1];
        return match ($frequency) {
            'weekly' => $minute . ' ' . $hour . ' * * ' . implode(',', array_values(array_unique(array_map(
                fn (mixed $day): int => max(0, min(6, (int) $day)),
                is_array($config['weekdays'] ?? null) && $config['weekdays'] !== [] ? $config['weekdays'] : [1],
            )))),
            'monthly' => $minute . ' ' . $hour . ' ' . max(1, min(31, (int) ($config['month_day'] ?? 1))) . ' * *',
            default => $minute . ' ' . $hour . ' * * *',
        };
    }

    private function isExpression(mixed $value): bool
    {
        return is_array($value) && in_array((string) ($value['mode'] ?? ''), ['fixed', 'expression', 'template'], true);
    }

    /** Valida a AST sem executar nenhum conteúdo fornecido pelo navegador. */
    private function assertExpressionStructures(mixed $value, int $depth = 0): void
    {
        if (!is_array($value)) {
            return;
        }
        if ($depth > 12) {
            throw new LogicException('Uma expressão ultrapassou a profundidade permitida.');
        }
        if (isset($value['mode']) && in_array((string) $value['mode'], ['fixed', 'expression', 'template'], true)) {
            $mode = (string) $value['mode'];
            if ($mode === 'fixed') {
                if (!array_key_exists('value', $value)) {
                    throw new LogicException('Um valor fixo está incompleto.');
                }
                return;
            }
            if ($mode === 'expression') {
                $this->assertNodeReference($value['expression'] ?? null);
                return;
            }
            $parts = $value['parts'] ?? null;
            if (!is_array($parts) || !array_is_list($parts) || count($parts) > 500) {
                throw new LogicException('Um template de expressão está inválido.');
            }
            foreach ($parts as $part) {
                if (!is_array($part)) {
                    throw new LogicException('Um trecho do template está inválido.');
                }
                if (($part['type'] ?? '') === 'text') {
                    if (!is_string($part['value'] ?? null) || strlen((string) $part['value']) > 32_000) {
                        throw new LogicException('Um trecho de texto do template está inválido.');
                    }
                } else {
                    $this->assertNodeReference($part);
                }
            }
            return;
        }
        if (isset($value['mode']) && (array_key_exists('expression', $value) || array_key_exists('parts', $value))) {
            throw new LogicException('O modo de uma expressão não é reconhecido.');
        }
        foreach ($value as $child) {
            $this->assertExpressionStructures($child, $depth + 1);
        }
    }

    private function assertNodeReference(mixed $reference): void
    {
        if (!is_array($reference) || ($reference['type'] ?? '') !== 'nodeReference'
            || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/', (string) ($reference['nodeId'] ?? '')) !== 1
            || !in_array((string) ($reference['accessor'] ?? 'item'), ['item', 'first', 'last', 'all'], true)
            || !is_array($reference['path'] ?? null) || count($reference['path']) > 32) {
            throw new LogicException('Uma referência de dados está inválida.');
        }
        foreach ($reference['path'] as $segment) {
            if (!is_int($segment) && (!is_string($segment) || preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $segment) !== 1)) {
                throw new LogicException('O caminho de uma referência de dados está inválido.');
            }
        }
    }

    /** @param array<string,bool> $nodeIds */
    private function assertExpressionNodeReferences(mixed $value, array $nodeIds, string $currentNodeId): void
    {
        if (!is_array($value)) {
            return;
        }
        if (($value['type'] ?? '') === 'nodeReference') {
            $sourceNodeId = (string) ($value['nodeId'] ?? '');
            if (!isset($nodeIds[$sourceNodeId]) || hash_equals($sourceNodeId, $currentNodeId)) {
                throw new LogicException('Uma expressão aponta para um node removido ou para a própria etapa.');
            }
            return;
        }
        foreach ($value as $child) {
            $this->assertExpressionNodeReferences($child, $nodeIds, $currentNodeId);
        }
    }

    /**
     * @param array<string,list<string>> $adjacency
     * @param array<mixed> $visiting
     * @param array<mixed> $visited
     */
    private function assertAcyclic(string $nodeId, array $adjacency, array $visiting, array &$visited): void
    {
        if (isset($visiting[$nodeId])) {
            throw new LogicException('Remova o ciclo entre etapas. Loops infinitos não são permitidos.');
        }
        if (isset($visited[$nodeId])) {
            return;
        }
        $visiting[$nodeId] = true;
        foreach ($adjacency[$nodeId] ?? [] as $target) {
            $this->assertAcyclic($target, $adjacency, $visiting, $visited);
        }
        $visited[$nodeId] = true;
    }

    /**
     * @param array<string,list<string>> $adjacency
     * @return array<mixed>
     * @param array<mixed> $found
     */
    private function reachableFrom(string $nodeId, array $adjacency, array $found = []): array
    {
        if (isset($found[$nodeId])) {
            return $found;
        }
        $found[$nodeId] = true;
        foreach ($adjacency[$nodeId] ?? [] as $target) {
            $found = $this->reachableFrom($target, $adjacency, $found);
        }
        return $found;
    }

    /**
     * @param array<string,mixed> $workflow
     * @return array<mixed>
     */
    public function trigger(array $workflow): array
    {
        return $workflow['nodes'][0];
    }

    /**
     * @param array<string,mixed> $workflow
     * @return null|array<mixed>
     */
    public function node(array $workflow, string $nodeId): ?array
    {
        foreach ($workflow['nodes'] as $node) {
            if (($node['id'] ?? null) === $nodeId) {
                return $node;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $workflow */
    public function nextNodeId(array $workflow, string $source, string $branch = 'default'): ?string
    {
        return $this->nextNodeIds($workflow, $source, $branch)[0] ?? null;
    }

    /**
     * @param array<string,mixed> $workflow
     * @return array<mixed>
     */
    public function nextNodeIds(array $workflow, string $source, string $branch = 'default'): array
    {
        $matches = [];
        $fallback = [];
        foreach ($workflow['edges'] as $edge) {
            if (($edge['source'] ?? null) !== $source) {
                continue;
            }
            if (($edge['branch'] ?? 'default') === $branch) {
                $matches[] = (string) $edge['target'];
            }
            if (($edge['branch'] ?? 'default') === 'default') {
                $fallback[] = (string) $edge['target'];
            }
        }
        return $matches !== [] ? array_values(array_unique($matches)) : array_values(array_unique($fallback));
    }

    /**
     * Retorna apenas a rota pedida, sem cair silenciosamente na rota padrão.
     * @param array<mixed> $workflow
     */
    public function exactNextNodeId(array $workflow, string $source, string $branch): ?string
    {
        foreach ($workflow['edges'] as $edge) {
            if (($edge['source'] ?? null) === $source && ($edge['branch'] ?? 'default') === $branch) {
                return (string) $edge['target'];
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $workflow
     * @return array<mixed>
     */
    public function incomingEdges(array $workflow, string $target): array
    {
        $incoming = array_values(array_filter(
            (array) ($workflow['edges'] ?? []),
            fn (mixed $edge): bool => is_array($edge) && ($edge['target'] ?? null) === $target,
        ));
        usort($incoming, fn (array $left, array $right): int => strcmp((string) ($left['target_port'] ?? 'input'), (string) ($right['target_port'] ?? 'input')));
        return $incoming;
    }

    /**
     * Cria um snapshot publicável contendo somente uma rota entre o gatilho e
     * o node escolhido. Assim um teste isolado valida e executa todos os seus
     * predecessores sem depender de nodes posteriores ainda em construção.
     *
     * @param array<string,mixed> $workflow
     * @return array<string,mixed>
     */
    public function sliceToNode(array $workflow, string $targetNodeId): array
    {
        $normalized = $this->normalize($workflow);
        $target = $this->node($normalized, $targetNodeId);
        if (!is_array($target)) {
            throw new LogicException('O node escolhido não existe neste rascunho.');
        }
        if (($target['disabled'] ?? false) === true) {
            throw new LogicException('Ative o node antes de executá-lo isoladamente.');
        }

        $triggerId = (string) $this->trigger($normalized)['id'];
        $required = [$targetNodeId => true];
        $queue = [$targetNodeId];
        while ($queue !== []) {
            $child = array_shift($queue);
            foreach ($normalized['edges'] as $edge) {
                if (($edge['target'] ?? null) !== $child) {
                    continue;
                }
                $source = (string) $edge['source'];
                if (isset($required[$source])) {
                    continue;
                }
                $required[$source] = true;
                $queue[] = $source;
            }
        }
        if (!isset($required[$triggerId])) {
            throw new LogicException('Conecte o node ao gatilho antes de executá-lo.');
        }
        $pathNodes = array_values(array_filter($normalized['nodes'], fn (array $node): bool => isset($required[(string) $node['id']])));
        $pathEdges = array_values(array_filter($normalized['edges'], fn (array $edge): bool => isset($required[(string) $edge['source']], $required[(string) $edge['target']])));
        return $this->normalize([
            'schemaVersion' => AutomationCatalog::SCHEMA_VERSION,
            'nodes' => $pathNodes,
            'edges' => $pathEdges,
        ], true);
    }
}
