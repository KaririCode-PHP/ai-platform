#!/usr/bin/env bash
# Runs tools/prove-budget.php on one database server, in a container that is there for this run only.
#
#     bash tools/ci/prove-budget-on.sh pgsql|mysql|mariadb IMAGE
#
# It needs Docker on Linux, because PHP reaches the server at the address of its container. No port is published.
set -euo pipefail
cd "$(dirname "$0")/../.."

engine="${1:?pgsql, mysql or mariadb}"
image="${2:?the image of the server, with its digest}"
server="budget-proof-$engine-$$"
password="$(openssl rand -hex 24)"

case "$engine" in
    pgsql)
        export POSTGRES_PASSWORD="$password"
        settings=(-e POSTGRES_USER=agent -e POSTGRES_DB=budget_proof -e POSTGRES_PASSWORD)
        ready=(pg_isready -q -h 127.0.0.1)
        ;;
    mysql)
        export MYSQL_PASSWORD="$password"
        settings=(-e MYSQL_RANDOM_ROOT_PASSWORD=1 -e MYSQL_DATABASE=budget_proof -e MYSQL_USER=agent -e MYSQL_PASSWORD)
        ready=(mysqladmin ping --silent -h 127.0.0.1)
        ;;
    mariadb)
        export MARIADB_PASSWORD="$password"
        settings=(-e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=budget_proof -e MARIADB_USER=agent -e MARIADB_PASSWORD)
        ready=(healthcheck.sh --connect --innodb_initialized)
        ;;
    *)
        echo "unknown engine: $engine" >&2
        exit 2
        ;;
esac

docker run --detach --rm --name "$server" "${settings[@]}" "$image" > /dev/null
trap 'docker rm --force --volumes "$server" > /dev/null' EXIT

# While a server is set up it answers inside of its container only, and none of these questions gets an answer.
for _ in {1..90}; do
    if docker exec "$server" "${ready[@]}" > /dev/null 2>&1; then break; fi
    sleep 1
done
docker exec "$server" "${ready[@]}"

address="$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$server")"
export PGHOST="$address" PGUSER=agent PGPASSWORD="$password" USER=agent
export KC_BUDGET_PROOF_MARIA=1 KC_BUDGET_PROOF_HOST="$address" KC_BUDGET_PROOF_PORT=3306 MARIADB_PASSWORD="$password"
php tools/prove-budget.php "$engine"
