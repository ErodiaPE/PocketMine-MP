#!/usr/bin/env bash
# Run against the packaged PHAR with worldgen loaded and no Java engine configured.
set -euo pipefail
php=$(realpath "$1")
phar=$(realpath "$2")
root=$(mktemp -d)
trap 'rm -rf "$root"' EXIT
cd "$root"

for source in properties yaml; do
	mkdir "$source"
	if [[ $source == properties ]]; then
		echo 'level-type=terraform' > "$source/server.properties"
	else
		printf 'worlds:\n  world:\n    generator: terraform\n' > "$source/pocketmine.yml"
		echo 'level-type=overworld' > "$source/server.properties"
	fi
	status=0
	timeout 30 "$php" -d worldgen.terraform_dir= "$phar" --no-wizard --disable-ansi --disable-readline \
		--auto-report.enabled=0 --anonymous-statistics.enabled=0 --data="$root/$source" \
		> "$source/output.log" 2>&1 || status=$?
	if [[ $status == 0 || $status == 124 || -e $source/worlds/world/level.dat ]] ||
		! grep -q 'worldgen.terraform_dir' "$source/output.log" ||
		grep -Eq 'AssumptionFailedError|CRITICAL|Stack trace' "$source/output.log"; then
		cat "$source/output.log"
		exit 1
	fi
done
