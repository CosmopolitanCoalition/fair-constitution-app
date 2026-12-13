#!/bin/sh
# W-0514: writes the memory use and the process count of every running container
# of this node to one file. `php artisan node:measure` stores that file.
#
# A container can read only its own numbers, so the app cannot see nginx, the
# chat server or the map loader. Run this on the HOST (it needs the docker CLI),
# from the application folder, then run the measurement:
#
#   ./scripts/node-measure-host.sh && docker compose exec app php artisan node:measure
#
# One line per container: service name, memory use and limit, process count,
# separated by tabs. The service name is the container name without the prefix.

root="$(cd "$(dirname "$0")/.." && pwd)"
# The prefix comes from the environment, then from the .env file of the box, then the default.
if [ -z "$CONTAINER_PREFIX" ] && [ -r "$root/.env" ]; then
    CONTAINER_PREFIX="$(sed -n 's/^CONTAINER_PREFIX=//p' "$root/.env" | tail -n 1 | tr -d '"\r')"
fi
prefix="${CONTAINER_PREFIX:-fc}"
dir="$root/storage/app/node-measure"
mkdir -p "$dir" || exit 1

# A failed docker call must not replace the last good file with an empty one.
stats="$(docker stats --no-stream --format '{{.Name}}	{{.MemUsage}}	{{.PIDs}}')" || exit 1
printf '%s\n' "$stats" \
    | awk -F '\t' -v p="${prefix}_" 'index($1, p) == 1 { print substr($1, length(p) + 1) "\t" $2 "\t" $3 }' \
    > "$dir/host.tsv.new" || exit 1
mv "$dir/host.tsv.new" "$dir/host.tsv"
chmod 644 "$dir/host.tsv" 2>/dev/null
echo "Wrote $(wc -l < "$dir/host.tsv") containers to $dir/host.tsv"
