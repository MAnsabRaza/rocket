#!/usr/bin/env bash
# Point 8 production evidence collector (READ-ONLY).
#
# Collects the facts referenced in Production_Issues_Point8_Report.md:
#   1. which CakePHP source tree the vhost loads
#   2. whether m9_builder / m9_access.log exist and where
#   3. the overlay records (SQL printed for the DBA, not executed)
#   4. the state of vendor/composer/platform_check.php
#
# This script only reads. It does not create, modify or delete anything.
#
# Usage:
#   bash point8_production_evidence.sh \
#     [cakephp-root] [laravel-root] [evidence-output-file]
#
# Defaults:
#   cakephp-root = /var/www/vhosts/dctrd.us/flinkiso.dctrd.us
#   laravel-root = /var/www/vhosts/dctrd.us/httpdocs
#   output       = ./point8_evidence_$(date +%Y%m%d_%H%M%S).txt

set -u

CAKE="${1:-/var/www/vhosts/dctrd.us/flinkiso.dctrd.us}"
LARAVEL="${2:-/var/www/vhosts/dctrd.us/httpdocs}"
OUT="${3:-./point8_evidence_$(date +%Y%m%d_%H%M%S).txt}"

exec > >(tee "$OUT") 2>&1

echo "Point 8 production evidence"
echo "generated: $(date -u '+%Y-%m-%d %H:%M:%S UTC')"
echo "host:      $(hostname)"
echo "php:       $(php -v 2>/dev/null | head -1)"
echo

section() { echo; echo "===== $1 ====="; }

section "1. CakePHP roots and entry point"
for p in "$CAKE" "$CAKE/app" "$CAKE/app/webroot" "$CAKE/app/webroot/app" "$CAKE/app/webroot/app/webroot"; do
    if [ -e "$p" ]; then
        printf 'exists  %s -> %s\n' "$p" "$(readlink -f "$p")"
        stat -c '        mtime=%y size=%s %n' "$p" 2>/dev/null || true
    else
        printf 'MISSING %s\n' "$p"
    fi
done

echo
echo "-- vhost document root --"
for conf in /var/www/vhosts/system/flinkiso.dctrd.us/conf/httpd.conf \
            /var/www/vhosts/system/flinkiso.dctrd.us/conf/nginx.conf; do
    [ -f "$conf" ] && grep -nE "DocumentRoot|root " "$conf" | head -5
done

echo
echo "-- key file comparison: flat vs nested --"
for rel in app/Model/AppModel.php app/Controller/AppController.php app/Controller/CustomTablesController.php; do
    for base in "$CAKE" "$CAKE/app/webroot"; do
        f="$base/$rel"
        if [ -f "$f" ]; then
            printf '%-95s %s %s\n' "$f" "$(md5sum "$f" | cut -d' ' -f1)" "$(stat -c '%s bytes, %y' "$f")"
        else
            printf '%-95s MISSING\n' "$f"
        fi
    done
done

echo
echo "-- builder code in CustomTablesController.php --"
for base in "$CAKE" "$CAKE/app/webroot"; do
    f="$base/app/Controller/CustomTablesController.php"
    if [ -f "$f" ]; then
        echo "$f"
        echo "   M9 transaction markers: $(grep -c 'm9Tx\|M9BuilderAbort\|builder_committed' "$f")"
        echo "   legacy builder methods: $(grep -c 'function _add_new_table\|function recreate\|function add_child' "$f")"
    fi
done

echo
echo "-- production stack frames (proves which tree executed) --"
LOG="$CAKE/app/tmp/logs/error.log"
if [ -f "$LOG" ]; then
    echo "flat-tree frames:   $(grep -c "/flinkiso\.dctrd\.us/app/\|/flinkiso\.dctrd\.us/lib/" "$LOG")"
    echo "web-root copy frames: $(grep -c "/flinkiso\.dctrd\.us/app/webroot/app/" "$LOG")"
else
    echo "error.log not found at $LOG"
fi

section "2. M9 runtime artefacts"
echo "-- app/tmp --"
ls -la "$CAKE/app/tmp" 2>/dev/null
echo
echo "-- app/tmp/logs --"
ls -la "$CAKE/app/tmp/logs" 2>/dev/null
echo
for f in "$CAKE/app/tmp/logs/m9_access.log" "$CAKE/app/webroot/app/tmp/logs/m9_access.log"; do
    if [ -f "$f" ]; then
        echo "$f: $(wc -l < "$f") lines, first=$(head -1 "$f" | cut -f1), last=$(tail -1 "$f" | cut -f1)"
    else
        echo "$f: not present"
    fi
done
echo
for d in "$CAKE/app/tmp/m9_builder" "$CAKE/app/webroot/app/tmp/m9_builder"; do
    if [ -d "$d" ]; then
        echo "$d: present, entries=$(find "$d" -mindepth 1 -maxdepth 1 | wc -l)"
    else
        echo "$d: not present"
    fi
done

section "3. Overlay records (run the SQL as a read-only user)"
cat <<'SQL'
SELECT id, code, is_active, current_version_id, created_at, updated_at
FROM iso_overlays ORDER BY id;

SELECT o.code, v.version_no, v.status, COUNT(i.id) AS items
FROM iso_overlays o
LEFT JOIN iso_overlay_versions v ON v.overlay_id = o.id
LEFT JOIN iso_overlay_items    i ON i.overlay_version_id = v.id
GROUP BY o.code, v.version_no, v.status
ORDER BY o.code, v.version_no;

SELECT o.code, a.target_type, COUNT(*) AS assignments
FROM iso_overlays o
LEFT JOIN iso_overlay_assignments a ON a.overlay_id = o.id
GROUP BY o.code, a.target_type;
SQL

section "4. composer platform_check.php"
PC="$LARAVEL/vendor/composer/platform_check.php"
if [ -f "$PC" ]; then
    echo "file: $PC"
    echo "md5:  $(md5sum "$PC" | cut -d' ' -f1)"
    echo
    head -20 "$PC"
    echo
    if grep -q 'if (false)' "$PC"; then
        echo "STATUS: check is DISABLED (if (false) wrapper present)"
    else
        echo "STATUS: check is enabled"
    fi
    grep -q '^\$issues = array();' "$PC" && echo "init: \$issues initialized" || echo "init: \$issues NOT initialized (warning cause)"
else
    echo "platform_check.php not found at $PC"
fi
echo
echo "-- installed versions --"
php -r '$d=json_decode(file_get_contents("'"$LARAVEL"'/vendor/composer/installed.json"),true); $p=$d["packages"]??$d; foreach($p as $x){ if(in_array($x["name"],["dragonmantank/cron-expression","laravel/framework"])) echo $x["name"]," ",$x["version"]," php:",($x["require"]["php"]??"-"),"\n"; }' 2>/dev/null || echo "could not read installed.json"

echo
echo "Evidence written to $OUT"
