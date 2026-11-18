<?php

declare(strict_types=1);

interface EmailProviderInterface
{
    /** @param array{to:string,subject:string,text:string,html:?string} $message @return array{accepted:bool,provider_id:?string,latency_ms:int} */
    public function send(array $message): array;

    /** @return array{ok:bool,latency_ms:int,server:string} */
    public function testConnection(): array;
}
