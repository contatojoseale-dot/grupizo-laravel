<?php

declare(strict_types=1);

namespace App\Domain\Campaigns;

use App\Domain\Campaigns\Support\CampaignDb;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Throwable;

final class CampaignScheduleDate
{
    private const TIMEZONE = 'America/Sao_Paulo';

    public function parseBroadcastSchedule(string $value, ?DateTimeImmutable $now = null): DateTimeImmutable
    {
        $timezone = new DateTimeZone(self::TIMEZONE);
        $scheduledAt = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s', $value, $timezone);
        $lastErrors = DateTimeImmutable::getLastErrors();
        if (!$scheduledAt instanceof DateTimeImmutable
            || (is_array($lastErrors) && (($lastErrors['warning_count'] ?? 0) > 0 || ($lastErrors['error_count'] ?? 0) > 0))
            || $scheduledAt->format('Y-m-d\\TH:i:s') !== $value) {
            throw new LogicException(__('campaigns.detail.feedback.escolha_uma_data_e_horario_validos_para_o_disparo'));
        }

        $minimumReference = $now ?? new DateTimeImmutable('now', $timezone);
        if ($scheduledAt <= $minimumReference->modify('+5 seconds')) {
            throw new LogicException(__('campaigns.detail.feedback.o_agendamento_precisa_estar_pelo_menos_alguns_segundos_no_fu'));
        }

        $maximumReference = $now ?? new DateTimeImmutable('now', $timezone);
        if ($scheduledAt > $maximumReference->modify('+366 days')) {
            throw new LogicException(__('campaigns.detail.feedback.o_agendamento_pode_ser_feito_para_no_maximo_366_dias'));
        }

        return $scheduledAt;
    }

    public function campaignScheduleDate(string $value, string $format): string
    {
        try {
            $timezone = new DateTimeZone(self::TIMEZONE);
            return (new DateTimeImmutable($value, $timezone))->setTimezone($timezone)->format($format);
        } catch (Throwable) {
            return '';
        }
    }

    public function campaignScheduleStorageDate(DateTimeImmutable $value, ?bool $postgreSql = null): string
    {
        $postgreSql ??= CampaignDb::isPostgreSql();

        return $postgreSql
            ? $value->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
            : $value->format('Y-m-d H:i:s');
    }
}
