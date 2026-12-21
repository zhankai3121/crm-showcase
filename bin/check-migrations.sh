#!/usr/bin/env bash
# 破壞性 migration 硬阻擋(部署關卡 CD-42 / C1.6)。細節與破例方式見 bin/check_migrations.py。
set -euo pipefail
exec python3 "$(dirname "$0")/check_migrations.py" "$@"
