#!/usr/bin/env bash
# Заглушка aws-cli для тестов S3PackageMirror.
#
# Держит «бакет» в каталоге MXP_FAKE_S3_STORE: объект — файл, его сумма — файл
# рядом с суффиксом .sha. Понимает ровно те вызовы, которые делает драйвер;
# всё остальное — ошибка, чтобы новый вызов не проскочил мимо теста.
set -u

store="${MXP_FAKE_S3_STORE:?MXP_FAKE_S3_STORE не задан}"
mkdir -p "$store"

key_path() { echo "$store/$(echo "$1" | tr '/' '_')"; }

case "$1 $2" in
  "s3api head-object")
    key=""
    while [ $# -gt 0 ]; do
      [ "$1" = "--key" ] && key="$2"
      shift
    done
    file="$(key_path "$key")"
    [ -f "$file" ] || exit 255
    sha="$(cat "$file.sha" 2>/dev/null || true)"
    if [ -n "$sha" ]; then
      printf '{"ContentLength":%s,"Metadata":{"sha256":"%s"}}\n' "$(stat -c%s "$file")" "$sha"
    else
      # Объект, залитый мимо драйвера: метаданных нет.
      printf '{"ContentLength":%s,"Metadata":{}}\n' "$(stat -c%s "$file")"
    fi
    ;;

  "s3 cp")
    source="$3"
    target="$4"
    meta=""
    while [ $# -gt 0 ]; do
      [ "$1" = "--metadata" ] && meta="${2#sha256=}"
      shift
    done
    case "$source" in
      s3://*)
        key="${source#s3://}"
        key="${key#*/}"
        file="$(key_path "$key")"
        [ -f "$file" ] || { echo "fatal error: object not found" >&2; exit 1; }
        cp "$file" "$target"
        ;;
      *)
        key="${target#s3://}"
        key="${key#*/}"
        file="$(key_path "$key")"
        cp "$source" "$file"
        [ -n "$meta" ] && printf '%s' "$meta" > "$file.sha"
        ;;
    esac
    ;;

  "s3api list-objects-v2")
    prefix=""
    while [ $# -gt 0 ]; do
      [ "$1" = "--prefix" ] && prefix="$2"
      shift
    done
    entries=""
    for file in "$store"/*; do
      [ -f "$file" ] || continue
      case "$file" in *.sha) continue;; esac
      name="$(basename "$file")"
      [ -n "$entries" ] && entries="$entries,"
      entries="$entries{\"Key\":\"${prefix}${name}\",\"Size\":$(stat -c%s "$file")}"
    done
    printf '{"Contents":[%s]}\n' "$entries"
    ;;

  *)
    echo "заглушка не знает вызова: $*" >&2
    exit 64
    ;;
esac
