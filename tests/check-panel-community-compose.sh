#!/usr/bin/env bash
set -euo pipefail

export POSTGRES_PASSWORD=fixture-postgres-password
export REDIS_PASSWORD=fixture-redis-password
export REDIS_URL=redis://redis:6379/0
export WHATSAPP_CONNECTOR_API_TOKEN=fixture-connector-token-32-characters
export WHATSAPP_CONNECTOR_CALLBACK_TOKEN=fixture-callback-token-32-characters

for file in compose.yaml compose.vps.yaml; do
  docker compose --env-file .env.example -f "$file" config --no-env-resolution --format json |
    php -r '
      $worker = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)["services"]["panel-community-worker"];
      $depends = array_column($worker["depends_on"], "condition");
      $storage = array_column($worker["volumes"], "target");
      $isDev = $argv[1] === "compose.yaml";
      if ($worker["command"] !== ["php", "artisan", "grupizo:panel-community-worker"]
          || $worker["init"] !== true || $worker["stop_signal"] !== "SIGTERM" || $worker["restart"] !== "unless-stopped"
          || !in_array("/var/www/grupizo/storage", $storage, true)
          || ($isDev && ($worker["image"] !== "grupizo-laravel-app:dev" || $depends !== ["service_healthy"]))
          || (!$isDev && ($worker["build"]["dockerfile"] !== "docker/php/Dockerfile"
              || $worker["depends_on"]["migrate"]["condition"] !== "service_completed_successfully"
              || $worker["depends_on"]["postgres"]["condition"] !== "service_healthy"
              || $worker["depends_on"]["redis"]["condition"] !== "service_healthy"))) {
          throw new RuntimeException("Unexpected panel community worker wiring in " . $argv[1]);
      }
    ' "$file"
done
