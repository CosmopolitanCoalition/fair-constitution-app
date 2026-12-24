# setup_txt.sh - the words of the install scripts, in the language of the person. Read with ".", never
# run alone. POSIX sh. It changes nothing and needs no network.
#
#   txt KEY "fallback" ['{NAME}' value ...]
#     prints the line KEY of setup_text.<language>.env, else of setup_text.env (English), else the
#     fallback. The fallback is the same text as the English line (tests/js/installerText.test.mjs).
#     Every {NAME} is replaced by its value.
#   txt_plain KEY "fallback" ...   the same, but English when the text holds a letter outside ASCII
#     (a boot menu draws no other letter).
#
# Before it is read, the script can set:
#   SETUP_TXT_DIR   the folder of the setup_text files
#   SETUP_TXT_ENV   a settings file with the line CGA_SETUP_LANG=<language> (the .env of the app)
# The language is CGA_SETUP_LANG of the shell, else of that file. With none, or with a language that has
# no text file, the lines are English. The Linux console (TERM=linux, no desktop) draws only a part of
# the letters: a language file that says "# console=no" is not used there.
_txt_lang="${CGA_SETUP_LANG:-}"
if [ -z "$_txt_lang" ] && [ -n "${SETUP_TXT_ENV:-}" ] && [ -f "$SETUP_TXT_ENV" ]; then
  _txt_lang="$(sed -n 's/^CGA_SETUP_LANG=\([A-Za-z-]*\).*/\1/p' "$SETUP_TXT_ENV" | tail -n 1)"
fi
_txt_en="${SETUP_TXT_DIR:-.}/setup_text.env"
_txt_own=""
case "$_txt_lang" in
  ""|en|*[!A-Za-z-]*) ;;
  *) _txt_own="${SETUP_TXT_DIR:-.}/setup_text.$_txt_lang.env"
     [ -f "$_txt_own" ] || _txt_own=""
     if [ -n "$_txt_own" ] && [ "${TERM:-}" = linux ] && grep -q '^# console=no' "$_txt_own"; then _txt_own=""; fi ;;
esac
# fill_in TEXT NAME VALUE prints TEXT with every NAME replaced by VALUE.
fill_in() {
  _fi_rest="$1"; _fi_out=""
  while :; do
    case "$_fi_rest" in *"$2"*) ;; *) break ;; esac
    _fi_out="$_fi_out${_fi_rest%%"$2"*}$3"
    _fi_rest="${_fi_rest#*"$2"}"
  done
  printf '%s' "$_fi_out$_fi_rest"
}
txt() {
  _tx_text="$2"
  for _tx_file in "$_txt_own" "$_txt_en"; do
    [ -n "$_tx_file" ] && [ -f "$_tx_file" ] || continue
    _tx_line="$(grep -m1 "^$1=" "$_tx_file" 2>/dev/null | tr -d '\r' || true)"
    if [ -n "$_tx_line" ]; then _tx_text="${_tx_line#*=}"; break; fi
  done
  shift 2
  while [ $# -ge 2 ]; do _tx_text="$(fill_in "$_tx_text" "$1" "$2")"; shift 2; done
  printf '%s' "$_tx_text"
}
txt_plain() {
  _tp_text="$(txt "$@")"
  if [ -n "$(printf '%s' "$_tp_text" | LC_ALL=C tr -d '\040-\176')" ]; then
    _tp_text="$(_txt_own=""; txt "$@")"
  fi
  printf '%s' "$_tp_text"
}
