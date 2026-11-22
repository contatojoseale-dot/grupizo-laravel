<dialog class="client-dialog campaign-detail-dialog campaign-schedules-dialog" id="campaign-schedules-dialog" aria-labelledby="campaign-schedules-title">
    <section>
        <button class="dialog-close" type="button" data-dialog-close aria-label="{{ __('common.close') }}">×</button>
        <header class="campaign-schedules-header"><p class="dashboard-kicker">{{ __('campaigns.detail.interface.central_de_agendamentos') }}</p><h2 id="campaign-schedules-title">{{ __('campaigns.detail.interface.tudo_que_ainda_esta_por_acontecer') }}</h2><p>{{ __('campaigns.detail.interface.edite_conteudo_destinos_e_entrega_ou_apague_um_agendamento_a') }}</p></header>
        @if ($pendingSchedules === [])
            <div class="campaign-schedules-empty"><span aria-hidden="true">◷</span><strong>{{ __('campaigns.detail.interface.nenhum_agendamento_pendente') }}</strong><p>{{ __('campaigns.detail.interface.os_proximos_disparos_e_atualizacoes_do_modelo_aparecerao_aqu') }}</p></div>
        @else
            <ol class="campaign-schedule-list">
                @foreach ($pendingSchedules as $pendingSchedule)
                    @php $scheduleType = (string) ($pendingSchedule['schedule_type'] ?? '');
                    $isPollSchedule = $scheduleType === 'poll';
                    $isBroadcastSchedule = in_array($scheduleType, ['broadcast', 'poll'], true);
                    $scheduleId = (int) ($pendingSchedule['id'] ?? 0);
                    $scheduleTargets = max(0, (int) ($pendingSchedule['target_count'] ?? 0));
                    $scheduleAt = (string) ($pendingSchedule['scheduled_for'] ?? '');
                    $scheduleDate = $scheduleDates->campaignScheduleDate($scheduleAt, 'd/m/Y · H:i:s');
                    $scheduleInput = $scheduleDates->campaignScheduleDate($scheduleAt, 'Y-m-d\\TH:i:s');
                    $scheduleTitle = $isPollSchedule ? __('campaigns.detail.interface.enquete') : ($isBroadcastSchedule ? __('campaigns.detail.feedback.disparo_em_massa') : __('campaigns.detail.feedback.atualizacao_do_modelo'));
                    $scheduleHasAudio = $isBroadcastSchedule && !$isPollSchedule && is_string($pendingSchedule['audio_path'] ?? null) && $pendingSchedule['audio_path'] !== '';
                    $scheduleSummary = $isBroadcastSchedule
                        ? (trim((string) ($pendingSchedule['message_text'] ?? '')) !== '' ? trim((string) $pendingSchedule['message_text']) : ($scheduleHasAudio ? __('campaigns.detail.feedback.mensagem_de_voz') : __('campaigns.detail.feedback.imagem_sem_legenda')))
                        : __('campaigns.detail.schedule.model_named', ['name' => trim((string) ($pendingSchedule['model_name'] ?? __('campaigns.metrics.communities.one')))]);
                    $scheduleTargetIds = $isBroadcastSchedule && is_array($pendingSchedule['community_instance_ids'] ?? null)
                        ? implode(',', array_map('intval', $pendingSchedule['community_instance_ids']))
                        : '';
                    $scheduleHasImage = $isBroadcastSchedule && !$isPollSchedule
                        ? is_string($pendingSchedule['image_path'] ?? null) && $pendingSchedule['image_path'] !== ''
                        : is_string($pendingSchedule['model_image_path'] ?? null) && $pendingSchedule['model_image_path'] !== ''; @endphp
                    <li class="campaign-schedule-card is-{{ $scheduleType }}">
                        <span class="campaign-schedule-icon" aria-hidden="true">{{ $isPollSchedule ? '◉' : ($isBroadcastSchedule ? '↗' : '↻') }}</span>
                        <div class="campaign-schedule-content"><small>{{ $isPollSchedule ? __('campaigns.detail.feedback.enquete_do_whatsapp') : ($isBroadcastSchedule ? __('campaigns.detail.feedback.disparo_em_massa') : __('campaigns.detail.feedback.modelo_de_comunidade')) }}</small><h3>{{ $scheduleTitle }}</h3><p>{{ $scheduleSummary !== '' ? $scheduleSummary : __('campaigns.detail.feedback.sem_descricao') }}</p><span>{{ trans_choice('campaigns.detail.counts.communities_selected', $scheduleTargets) }}</span></div>
                        <time datetime="{{ $scheduleAt }}"><small>{{ __('campaigns.detail.interface.programado_para') }}</small><strong>{{ $scheduleDate !== '' ? $scheduleDate : __('campaigns.detail.feedback.horario_indisponivel') }}</strong></time>
                        <div class="campaign-schedule-actions">
                            @if ($isPollSchedule)
                            <button class="profile-number-button" type="button" data-poll-schedule-edit
                                data-schedule-id="{{ $scheduleId }}"
                                data-schedule-at="{{ $scheduleInput }}"
                                data-schedule-question="{{ (string) ($pendingSchedule['message_text'] ?? '') }}"
                                data-schedule-options="{{ json_encode($pendingSchedule['poll_options'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}"
                                data-schedule-selectable-count="{{ (int) ($pendingSchedule['poll_selectable_count'] ?? 1) }}"
                                data-schedule-target-ids="{{ $scheduleTargetIds }}">{{ __('common.edit') }}</button>
                            @else
                            <button class="profile-number-button" type="button" data-schedule-edit
                                data-schedule-type="{{ $scheduleType }}"
                                data-schedule-id="{{ $scheduleId }}"
                                data-schedule-at="{{ $scheduleInput }}"
                                data-schedule-message="{{ (string) ($pendingSchedule['message_text'] ?? '') }}"
                                data-schedule-target-ids="{{ $scheduleTargetIds }}"
                                data-schedule-has-image="{{ $scheduleHasImage ? 'true' : 'false' }}"
                                data-schedule-has-audio="{{ $scheduleHasAudio ? 'true' : 'false' }}"
                                data-schedule-audio-url="{{ $scheduleHasAudio ? route('campaigns.broadcast-audio', ['campaign' => $campaignId, 'broadcast' => $scheduleId]) : '' }}"
                                data-schedule-disable-replies="{{ (int) ($pendingSchedule['disable_replies'] ?? 0) === 1 ? 'true' : 'false' }}"
                                data-schedule-model-name="{{ (string) ($pendingSchedule['model_name'] ?? '') }}"
                                data-schedule-model-description="{{ (string) ($pendingSchedule['model_description'] ?? '') }}"
                                data-schedule-general-chat="{{ (int) ($pendingSchedule['general_chat_enabled'] ?? 0) === 1 ? 'true' : 'false' }}">{{ __('common.edit') }}</button>
                            @endif
                            <button class="profile-number-button is-danger" type="button" data-schedule-delete data-schedule-type="{{ $scheduleType }}" data-schedule-id="{{ $scheduleId }}" data-schedule-title="{{ $scheduleTitle }}">{{ __('campaigns.detail.interface.apagar') }}</button>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
</dialog>

<dialog class="confirm-dialog campaign-detail-dialog campaign-schedule-delete-dialog" id="campaign-schedule-delete-dialog" aria-labelledby="campaign-schedule-delete-title">
    <form method="post"><p class="dashboard-kicker">{{ __('campaigns.detail.interface.cancelar_agendamento') }}</p><h2 id="campaign-schedule-delete-title">{{ __('campaigns.detail.interface.apagar_este_agendamento') }}</h2><p data-schedule-delete-copy>{{ __('campaigns.detail.interface.essa_acao_cancela_a_execucao_no_whatsapp_e_remove_este_agend') }}</p><div class="campaign-safe-note is-warning"><span aria-hidden="true">!</span><p><strong data-schedule-delete-name>{{ __('campaigns.metrics.schedules.one') }}</strong><small>{{ __('campaigns.detail.interface.ele_nao_podera_ser_recuperado_depois_de_apagado') }}</small></p></div><input type="hidden" name="schedule_id" data-schedule-delete-id><input type="hidden" name="schedule_type" data-schedule-delete-type><input type="hidden" name="action" value="delete_campaign_schedule">@csrf<div class="confirm-actions"><button class="confirm-cancel" type="button" data-dialog-close>{{ __('common.back') }}</button><button class="confirm-delete" type="submit">{{ __('campaigns.detail.interface.apagar_agendamento') }}</button></div></form>
</dialog>
