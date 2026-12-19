#!/usr/bin/env bash
# KB_IMAGE=<local Kanboard image, PHP 8.4+> bash Test/e2e/mcp.sh /path/to/McpServer [shots-dir]
# Calls both Hot Dog Press MCP tools over HTTP on a throwaway container, with this checkout and an unpacked McpServer
# 0.7.0 or later mounted read-only, then opens the zine it made in the editor (headless Chromium) and checks that no
# text is cut where the tool said it fits.
# Needs the suite's testing/entrypoint-dev.sh, Docker, Node 20+ and Playwright. Set PLUGINS to the suite root if this
# checkout is not directly inside it. PORT picks the loopback port, SUBNET (for example 10.213.91.0/24) a private
# network for when Docker's address pools are full.
set -euo pipefail
mcp=$(cd "${1:?Pass the McpServer directory}" && pwd)
shots=$(realpath -m "${2:-$(dirname "$0")/shots}")
cd "$(dirname "$0")/../.."
name=hotdogpress-mcp-e2e-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker volume rm "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT
free_port() {
    for port in $(seq 18200 18299); do
        (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null || { echo "$port"; return; }
    done
    echo 'No free port in 18200-18299' >&2; return 1
}
port=${PORT:-$(free_port)}
network=()
if [[ -n "${SUBNET:-}" ]]; then
    docker network create --subnet "$SUBNET" "$name" >/dev/null
    network=(--network "$name")
fi
docker run --pull=never -d --name "$name" "${network[@]}" -p "127.0.0.1:$port:80" \
    -v "$name:/var/www/app/data" --tmpfs /var/www/app/plugins:mode=0777 \
    -v "$mcp:/var/www/app/plugins/McpServer:ro" \
    -v "$PWD:/var/www/app/plugins/HotDogPress:ro" \
    -v "${PLUGINS:-$(dirname "$PWD")}/testing/entrypoint-dev.sh:/tmp/e2e-entry.sh:ro" \
    --entrypoint /bin/bash "${KB_IMAGE:?Choose a local Kanboard image}" /tmp/e2e-entry.sh >/dev/null
# The first requests may meet a half-made database: wait for a healthy answer, not for any answer.
for i in {1..60}; do
    health=$(curl -s "http://127.0.0.1:$port/mcp/health" || true)
    [[ $health == *'"status":"ok"'* ]] && break
    if [[ $i == 60 ]]; then echo "No MCP health: $health" >&2; exit 1; fi
    sleep 1
done
echo "$health"
umask 077
docker exec -i -e PORT="$port" -u nginx "$name" php >"$work/fixture.json" <<'PHP'
<?php
require '/var/www/app/app/common.php';
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

$container['configModel']->save(['application_url' => 'http://127.0.0.1:'.getenv('PORT').'/', 'mcpserver_limit_user_per_min' => 5000]);
$project = $container['projectModel']->create(['name' => 'Garden club']);
$other = $container['projectModel']->create(['name' => 'Other']);
$tokens = new TokenStore($container['db']);
$issued = [];
foreach (['member' => [$project, Role::PROJECT_MEMBER], 'viewer' => [$project, Role::PROJECT_VIEWER], 'outsider' => [$other, Role::PROJECT_MANAGER]] as $user => [$in, $role]) {
    $id = $container['userModel']->create(['username' => $user, 'password' => 'fixture-'.$user]);
    $container['projectUserRoleModel']->addUser($in, $id, $role);
    $issued[$user] = $user.':'.$tokens->issue($id, 'e2e', 'write', null)['token'];
}
$issued['reader'] = 'member:'.$tokens->issue($container['userModel']->getIdByUsername('member'), 'e2e read', 'read', null)['token'];
echo json_encode(['project' => $project, 'other' => $other, 'tokens' => $issued], JSON_THROW_ON_ERROR);
PHP
mkdir -p "$shots"
KB_URL="http://127.0.0.1:$port" node Test/e2e/mcp.mjs "$work/fixture.json" "$shots"
