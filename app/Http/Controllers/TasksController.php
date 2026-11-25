<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Clients\ClientContext;
use App\Domain\Tasks\BackgroundTasks;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Central de tarefas: operações longas do usuário, consultadas pelo painel em public/assets/js/task-center.js. */
final class TasksController extends Controller
{
    public function __construct(
        private readonly BackgroundTasks $tasks,
        private readonly ClientContext $clientContext,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $userId = $user instanceof User ? (int) $user->id : 0;
        $client = $this->clientContext->current($userId, $request);
        $tasks = $this->tasks->recentForUser($userId, $client['id'] ?? null);
        $active = count(array_filter($tasks, static fn (array $task): bool => in_array($task['state'], ['queued', 'running'], true)));

        foreach ($tasks as &$task) {
            $task['url'] = route('campaigns.show', ['campaign' => $task['campaign_id']]);
        }
        unset($task);

        return response()
            ->json(['tasks' => $tasks, 'active' => $active], 200, [], JSON_UNESCAPED_UNICODE)
            ->header('Cache-Control', 'no-store, private');
    }
}
