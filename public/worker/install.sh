#!/usr/bin/env bash
# Grupizo external worker installer (Ubuntu/Debian).
# The panel (Configurações → Instalação → Workers) prints the exact command:
#   curl -fsSL https://GRUPIZO/worker/install.sh | sudo bash -s -- https://GRUPIZO PAIRING_CODE
# Update a worker installed before automatic updates existed (keeps its pairing):
#   curl -fsSL https://GRUPIZO/worker/install.sh | sudo bash -s -- update
set -euo pipefail

write_updater() {
  # Runs as root before every start (ExecStartPre=+): fetches the worker from the installation it is paired
  # with, so a restart always brings the installation's current version. A failed download keeps the old one.
  cat > /opt/grupizo-worker/update.sh <<'UPDATER'
#!/bin/sh
set -eu
url=$(python3 -c 'import json; print(json.load(open("/etc/grupizo-worker/config.json"))["url"])')
case "$url" in https://*) ;; *) exit 0 ;; esac
tmp=/opt/grupizo-worker/grupizo-worker.py.new
if curl -fsSL --proto '=https' --proto-redir '=https' --max-time 30 -A "Grupizo-Worker-Updater/1.1" "$url/worker/grupizo-worker.py" -o "$tmp" && python3 -m py_compile "$tmp"; then
  mv "$tmp" /opt/grupizo-worker/grupizo-worker.py
  chmod 0755 /opt/grupizo-worker/grupizo-worker.py
else
  rm -f "$tmp"
fi
UPDATER
  chmod 0755 /opt/grupizo-worker/update.sh
}

write_unit() {
  cat > /etc/systemd/system/grupizo-worker.service <<'UNIT'
[Unit]
Description=Grupizo external worker
Wants=network-online.target
After=network-online.target

[Service]
ExecStartPre=-+/opt/grupizo-worker/update.sh
ExecStart=/usr/bin/python3 /opt/grupizo-worker/grupizo-worker.py run
LoadCredential=config:/etc/grupizo-worker/config.json
DynamicUser=yes
Restart=always
RestartSec=5
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
RestrictNamespaces=yes
LockPersonality=yes
MemoryDenyWriteExecute=yes
SystemCallArchitectures=native

[Install]
WantedBy=multi-user.target
UNIT
}

start_service() {
  systemctl daemon-reload
  systemctl enable --now grupizo-worker.service >/dev/null
  systemctl restart grupizo-worker.service
  sleep 3
  if systemctl is-active --quiet grupizo-worker.service; then
    echo "$1"
    echo "Logs: journalctl -u grupizo-worker -f"
  else
    echo "O serviço não iniciou. Veja: journalctl -u grupizo-worker -n 50" >&2
    exit 1
  fi
}

main() {
  [[ $EUID -eq 0 ]] || { echo "Execute como root (sudo)." >&2; exit 1; }
  command -v systemctl >/dev/null 2>&1 || { echo "Este instalador precisa do systemd." >&2; exit 1; }
  if ! command -v python3 >/dev/null 2>&1; then
    echo "Instalando Python 3..."
    apt-get update -qq && apt-get install -y -qq python3 >/dev/null
  fi

  if [[ "${1:-}" == "update" ]]; then
    [[ -f /etc/grupizo-worker/config.json ]] || { echo "Nenhum worker pareado nesta máquina. Use o comando de instalação do painel." >&2; exit 1; }
    install -d -m 0755 /opt/grupizo-worker
    write_updater
    /opt/grupizo-worker/update.sh
    write_unit
    start_service "Worker atualizado. Ele passa a se atualizar sozinho a cada nova versão."
    return
  fi

  local url="${1:-}" code="${2:-}"
  [[ "$url" =~ ^https://[A-Za-z0-9.-]+(:[0-9]+)?$ ]] || { echo "Endereço da Grupizo inválido. Copie o comando do painel." >&2; exit 1; }
  [[ "$code" =~ ^[A-Za-z0-9_-]{20,64}$ ]] || { echo "Código de pareamento inválido. Copie o comando do painel." >&2; exit 1; }

  echo "Baixando o worker de $url ..."
  install -d -m 0755 /opt/grupizo-worker
  curl -fsSL --proto '=https' --proto-redir '=https' -A "Grupizo-Worker-Installer/1.1" "$url/worker/grupizo-worker.py" -o /opt/grupizo-worker/grupizo-worker.py.new
  python3 -m py_compile /opt/grupizo-worker/grupizo-worker.py.new
  mv /opt/grupizo-worker/grupizo-worker.py.new /opt/grupizo-worker/grupizo-worker.py
  chmod 0755 /opt/grupizo-worker/grupizo-worker.py

  echo "Pareando com a instalação..."
  install -d -m 0700 /etc/grupizo-worker
  python3 /opt/grupizo-worker/grupizo-worker.py pair "$url" "$code" --config /etc/grupizo-worker/config.json

  write_updater
  write_unit
  start_service "Worker instalado e ativo. Ele já aparece como online no painel."
}

main "$@"
