#!/usr/bin/env bash
# This plugin's MCP tools over HTTP, checked against its web page, on a throwaway Kanboard.
# Usage: bash Test/e2e/mcp.sh /path/to/McpServer [/path/to/another/plugin …]   (KB_IMAGE is optional)
# The same in every Life OS plugin: mcp.sh, mcp-seed.php and mcp-client.mjs. Only mcp.mjs differs.
set -euo pipefail
: "${1:?Pass a McpServer checkout}"
plugins=("$(cd "$(dirname "$0")/../.." && pwd)")
for path in "$@"; do plugins+=("$(cd "$path" && pwd)"); done
cd "${plugins[0]}"
plugin_name() { sed -nE 's/^namespace Kanboard\\Plugin\\([A-Za-z0-9]+);.*/\1/p' "$1/Plugin.php"; }
name=kb-mcp-$(plugin_name . | tr '[:upper:]' '[:lower:]')-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT

cat >"$work/entry.sh" <<'ENTRY'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
ENTRY
chmod -R a+rX "$work"
mounts=()
for path in "${plugins[@]}"; do
    mounts+=(-v "$path:/var/www/app/plugins/$(plugin_name "$path"):ro")
done
# Docker takes a free port from the range.
docker run --pull=never -d --name "$name" -p 127.0.0.1:18200-18299:80 -e LOG_DRIVER=stderr \
    --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 \
    "${mounts[@]}" -v "$work/entry.sh:/tmp/entry.sh:ro" \
    --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
origin=http://$(docker port "$name" 80/tcp | head -1)
for i in {1..120}; do
    if curl -fs "$origin/mcp/health" | grep '"status":"ok"'; then break; fi
    if [[ $i == 120 ]]; then docker logs "$name" | tail -20 >&2; exit 1; fi
    sleep 0.5
done

umask 077
docker exec -i -u nginx "$name" php <Test/e2e/mcp-seed.php >"$work/seed.json"
node Test/e2e/mcp.mjs "$origin" "$work/seed.json"
if docker logs "$name" 2>&1 | grep -E 'refused provider|PHP (Warning|Fatal|Deprecated)|failed with'; then
    echo 'Unexpected lines in the server log' >&2
    exit 1
fi
echo 'PASS nothing refused and no PHP errors in the server log'
