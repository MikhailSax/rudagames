#!/usr/bin/env bash
set -Eeuo pipefail

if [[ $# != 3 || ( "$1" != rehearse && "$1" != publish ) || ! "$3" =~ ^[0-9a-f]{40}$ ]]; then
    echo 'Usage: deploy.sh rehearse|publish RELEASE_DIRECTORY EXPECTED_LIVE_SHA' >&2
    exit 2
fi

mode=$1
helpers=$(cd -- "$(dirname -- "$0")" && pwd -P)
base=$(cd -- "$2" && pwd -P)
expected=$3
live="$HOME/www/quizuu.ru"
candidate="$base/candidate"
origin=https://quizuu.ru
stage=rudagames-stage-4cb14e5d813c
php=/opt/php/8.3/bin/php
sha=$(cat "$base/release-sha.txt")
source_db="$live/database/database.sqlite"
candidate_db="$candidate/database/database.sqlite"

umask 077
[[ "$base" == "$HOME/.quizuu-releases/"* && "$sha" =~ ^[0-9a-f]{40}$ && "$sha" != "$expected" ]]
test -f "$base/expected-migrations.txt"
test -s "$base/build/manifest.json"
exec 8>"$HOME/.quizuu-releases/deploy.lock"
flock -n 8
test "$(cat "$live/public/release-sha.txt")" = "$expected"
test "$(git -C "$live" rev-parse HEAD)" = "$expected"
test -z "$(git -C "$live" status --porcelain --untracked-files=no)"
test -s "$source_db"
test ! -e "$live/storage/framework/down"
test "$(stat -c %d "$base")" = "$(stat -c %d "$live")"

snapshot() {
    test ! -e "$2"
    sqlite3 -readonly "$1" ".timeout 5000" ".backup '$2'"
}

check_runtime() {
    "$php" "$helpers/smoke.php" "$1" runtime
}

verify_helpers() {
    for file in deploy.sh smoke.php verify.php; do
        git -C "$candidate" show "$sha:scripts/production/$file" | cmp - "$helpers/$file"
    done
}

rehearsal_stamp() {
    printf '%s\n' "$expected" "$sha"
    sha256sum "$base/expected-migrations.txt" "$base/build/manifest.json"
}

migrate() {
    test ! -L "$candidate_db"
    test ! -e "$candidate_db-wal"
    test ! -e "$candidate_db-shm"
    test ! -e "$candidate_db-journal"
    cp -- "$1" "$candidate_db"
    check_runtime "$candidate"
    (cd "$candidate" && "$php" artisan migrate --force --no-interaction --no-ansi)
    "$php" "$helpers/verify.php" "$1" "$candidate_db" "$base/expected-migrations.txt"
}

http_status() {
    curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "$@"
}

if [[ "$mode" == rehearse ]]; then
    test ! -e "$candidate"
    check_runtime "$live"
    mkdir "$candidate"
    rsync -a --exclude='/database/database.sqlite*' --exclude='/public/release-sha.txt.next' "$live/" "$candidate/"
    git -C "$candidate" bundle verify "$base/code.bundle"
    release_ref=$(git bundle list-heads "$base/code.bundle" | awk -v sha="$sha" '$1 == sha { print $2; exit }')
    test -n "$release_ref"
    git -C "$candidate" fetch --no-tags "$base/code.bundle" "$release_ref"
    git -C "$candidate" checkout --detach "$sha"
    test "$(git -C "$candidate" rev-parse HEAD)" = "$sha"
    verify_helpers
    cmp "$live/composer.lock" "$candidate/composer.lock"
    for dir in database public bootstrap/cache storage/app storage/logs storage/framework storage/framework/sessions; do
        test "$(realpath "$candidate/$dir")" = "$candidate/$dir"
    done
    test ! -L "$candidate/public/build"
    rsync -a --chmod=Du=rwx,Dgo=rx,Fu=rw,Fgo=r "$base/build/" "$candidate/public/build/"
    (cd "$candidate" && "$php" artisan config:clear --no-ansi && "$php" artisan view:clear --no-ansi)
    snapshot "$source_db" "$base/rehearsal.sqlite"
    migrate "$base/rehearsal.sqlite"
    "$php" "$helpers/smoke.php" "$candidate" normal
    (cd "$candidate" && "$php" artisan view:cache --no-ansi && "$php" artisan view:clear --no-ansi)
    (
        cd "$candidate"
        bypass=$(openssl rand -hex 24)
        trap '"$php" artisan up --no-ansi >/dev/null' EXIT
        "$php" artisan down --secret="$bypass" --retry=20 --no-ansi >/dev/null
        "$php" "$helpers/smoke.php" "$candidate" maintenance
        "$php" artisan up --no-ansi >/dev/null
        trap - EXIT
    )
    test ! -e "$candidate/storage/framework/down"
    rehearsal_stamp > "$base/rehearsal-ready"
    printf 'REHEARSAL_OK %s\n' "$sha"
    exit 0
fi

rehearsal_stamp | cmp - "$base/rehearsal-ready"
test ! -e "$base/previous-site"
test ! -e "$base/production-before.sqlite"
test "$(git -C "$candidate" rev-parse HEAD)" = "$sha"
verify_helpers
test -z "$(git -C "$candidate" status --porcelain --untracked-files=no)"
test ! -e "$candidate/storage/framework/down"
cmp "$candidate/.env" "$live/.env"
check_runtime "$live"
check_runtime "$candidate"
if [[ -f "$HOME/.quizuu-tg-poll/lock" ]]; then
    exec 6<>"$HOME/.quizuu-tg-poll/lock"
    flock -w 80 6
fi
exec 9>"$live/storage/framework/production-clients-cron.lock"
flock -w 20 9

restore=1
rollback() {
    local result=$?
    if [[ "$restore" == 1 ]]; then
        if [[ -d "$base/previous-site" ]]; then
            if [[ -d "$live" ]]; then mv -T "$live" "$base/failed-site"; fi
            mv -T "$base/previous-site" "$live"
        fi
        if [[ -f "$live/artisan" ]]; then (cd "$live" && "$php" artisan up --no-ansi); fi
        if [[ -f "$candidate/artisan" ]]; then (cd "$candidate" && "$php" artisan up --no-ansi); fi
        printf 'PREVIOUS_SITE_RESTORED exit=%s\n' "$result"
    fi
    rm -f "$base/maintenance.cookies"
    exit "$result"
}
trap rollback EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
bypass=$(openssl rand -hex 24)
(cd "$live" && "$php" artisan down --secret="$bypass" --retry=20 --no-ansi >/dev/null)
test "$(http_status "$origin/login")" = 503
(cd "$candidate" && "$php" artisan down --secret="$bypass" --retry=20 --no-ansi >/dev/null)
rsync -a "$live/storage/app/" "$candidate/storage/app/"
rsync -a "$live/storage/logs/" "$candidate/storage/logs/"
rsync -a "$live/storage/framework/sessions/" "$candidate/storage/framework/sessions/"
cp -p "$live/storage/framework/production-clients-cron.lock" "$candidate/storage/framework/production-clients-cron.lock"
exec 7>"$candidate/storage/framework/production-clients-cron.lock"
flock -n 7
snapshot "$source_db" "$base/production-before.sqlite"
sha256sum "$base/production-before.sqlite" > "$base/production-before.sha256"
migrate "$base/production-before.sqlite"
"$php" "$helpers/smoke.php" "$candidate" maintenance
snapshot "$source_db" "$base/production-last-check.sqlite"
cmp "$base/production-before.sqlite" "$base/production-last-check.sqlite"

mv -T "$live" "$base/previous-site"
mv -T "$candidate" "$live"
jar="$base/maintenance.cookies"
test "$(http_status -c "$jar" "$origin/$bypass")" = 302
for path in / /login /play/login /up; do
    result=$(http_status -b "$jar" "$origin$path")
    printf 'HTTP %s %s\n' "$result" "$path"
    test "$result" = 200
done
"$php" "$helpers/smoke.php" "$live" maintenance
test "$(http_status "$origin/$stage/")" = 401
asset=$("$php" -r 'echo json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["resources/js/app.js"]["file"];' "$live/public/build/manifest.json")
test -n "$asset"
test "$(http_status "$origin/build/$asset")" = 200

(cd "$live" && "$php" artisan up --no-ansi)
# Once open, the new database can receive writes. Keep it in place if a public check fails.
restore=0
for path in / /login /play/login /up; do
    result=$(http_status "$origin$path")
    printf 'PUBLIC_HTTP %s %s\n' "$result" "$path"
    test "$result" = 200
done

install -m 0644 "$base/release-sha.txt" "$live/public/release-sha.txt.next"
mv -f "$live/public/release-sha.txt.next" "$live/public/release-sha.txt"
touch "$base/published"
printf 'PUBLISHED %s\n' "$sha"
