#!/usr/bin/env bash
# Garante que todo endpoint (front/ e ajax/) exija autenticação ou direito.
# Uso: check-endpoints.sh [diretório-raiz-do-plugin]
set -u
cd "${1:-.}"

# Qualquer uma destas chamadas conta como proteção de acesso.
GUARD='Session::(checkRight|checkRightsOr|checkCentralAccess|checkHelpdeskAccess|checkLoginUser|checkValidSessionId)\s*\('

fail=0
files=()
for d in front ajax; do
  [ -d "$d" ] || continue
  while IFS= read -r -d '' f; do files+=("$f"); done < <(find "$d" -name '*.php' -print0 | sort -z)
done

if [ "${#files[@]}" -eq 0 ]; then
  echo "Nenhum endpoint em front/ ou ajax/."
  exit 0
fi

for f in "${files[@]}"; do
  if ! grep -qE "$GUARD" "$f"; then
    echo "::error file=$f::Endpoint sem checagem de acesso (use Session::checkRight, checkLoginUser ou equivalente)."
    fail=1
  fi

  # O GLPI já valida o token CSRF no bootstrap; chamar de novo consome o token e falha.
  if grep -vE '^\s*(//|\*|/\*|#)' "$f" | grep -qE 'Session::(checkCSRF|validateCSRF)\s*\('; then
    echo "::warning file=$f::Chamada manual a checkCSRF: o GLPI já valida o CSRF no bootstrap e uma segunda chamada falha."
  fi
done

[ "$fail" -eq 0 ] && echo "OK: ${#files[@]} endpoint(s) com checagem de acesso."
exit "$fail"
