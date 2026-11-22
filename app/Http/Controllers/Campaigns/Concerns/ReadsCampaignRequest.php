<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns\Concerns;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Leitura dos parâmetros comuns às rotas da campanha: identificadores positivos na query e o usuário logado.
 */
trait ReadsCampaignRequest
{
    private function positiveQuery(Request $request, string $name): ?int
    {
        $value = filter_var($request->query($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($value) ? $value : null;
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
