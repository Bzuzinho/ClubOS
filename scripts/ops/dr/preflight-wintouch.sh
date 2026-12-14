#!/usr/bin/env bash
# First deployment with encrypted Wintouch settings and private receipt recovery.
set -Eeuo pipefail
umask 077
here="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
source "${here}/common.sh"
dr_require_root
dr_require_file "${DR_ENABLED_MARKER}"
dr_require_file "${DR_APP_DIR}/artisan"
dr_require_file "${DR_APP_DIR}/.env"
dr_require_command python3
dr_load_config
port="$(dr_read_app_env DB_PORT)"
database="$(dr_read_app_env DB_DATABASE)"
size="$(sudo -u postgres "${DR_PSQL}" -X -p "${port:-5433}" -d "${database}" -Atqc 'select pg_database_size(current_database())')"
[[ "$size" =~ ^[0-9]+$ ]] || dr_die 'Tamanho da base indisponível'
files="$(du -sb "${DR_APP_DIR}/storage/app" | awk '{print $1}')"
free="$(df -B1 --output=avail /tmp | tail -1 | tr -d ' ')"
(( free > 4 * (size + files) + 536870912 )) || dr_die 'Espaço insuficiente para ensaio de recuperação'
dr_log 'Espaço temporário verificado. A criar cópia prévia sem rotação de arquivos.'
work="$(mktemp -d /tmp/clubos-check.XXXXXXXX)"
trap 'rm -rf -- "${work}"' EXIT
export DR_LOCAL_BACKUP_DIR="${work}"
ENV_FILE="${DR_APP_DIR}/.env" BACKUP_DIR="${work}" bash "${here}/../database/backup-local-postgres.sh"
dump="$(dr_require_fresh_dump)"
DR_PREDEPLOY=1 bash "${here}/backup-offsite.sh"
marker="${DR_STATE_DIR}/last-offsite-success"
grep -Fxq "source_dump=$(basename "${dump}")" "${marker}" || dr_die 'Cópia externa não corresponde ao dump atual'
archive="$(sed -n 's/^archive=//p' "${marker}")"
[[ -n "$archive" ]] || dr_die 'Arquivo externo não identificado'
DR_PREDEPLOY=1 bash "${here}/restore-test-offsite.sh"
restored="${DR_STATE_DIR}/last-restore-test-success"
object="$(sed -n 's/^object=//p' "${restored}")"
[[ "${object##*/}" == "$archive" ]] || dr_die 'Restauro de um arquivo diferente'
grep -E '^receipt_pdf_count=[0-9]+$' "${marker}"
grep -E '^receipt_rows_verified=[0-9]+$' "${restored}"
dr_log 'Cópia externa, configuração, restauro e recibos verificados'
