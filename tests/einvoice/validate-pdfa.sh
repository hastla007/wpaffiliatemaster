#!/usr/bin/env bash
# Validates the sample ZUGFeRD / Factur-X credit notes (tests/einvoice/generate.php writes them to
# <samples dir>/pdfa) as PDF/A-3b with veraPDF, the validator of the PDF Association, at the
# version pinned in tests/einvoice/verapdf/pom.xml (resolved from Maven Central with checksum
# verification). Every PDF must be reported compliant; at least one PDF must exist.
#
#   tests/einvoice/validate-pdfa.sh <samples dir> <work dir>
#
# Requires Java 11+ and Maven.
set -euo pipefail

samples="${1:?samples directory}/pdfa"
work="${2:?work directory}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
mkdir -p "$work/verapdf-lib" "$work/reports"

shopt -s nullglob
pdfs=("$samples"/*.pdf)
if [ "${#pdfs[@]}" -eq 0 ]; then
  echo "No sample PDF in $samples" >&2
  exit 1
fi

mvn -q -B -f "$here/verapdf/pom.xml" dependency:copy-dependencies -DoutputDirectory="$work/verapdf-lib" -DincludeScope=runtime

status=0
for pdf in "${pdfs[@]}"; do
  report="$work/reports/$(basename "$pdf" .pdf).verapdf.txt"
  # --flavour 3b: PDF/A-3 conformance level B (what Factur-X / ZUGFeRD require).
  java -cp "$work/verapdf-lib/*" org.verapdf.apps.GreenfieldCliWrapper --flavour 3b --format text --verbose "$pdf" >"$report" 2>&1 || true
  if grep -q '^PASS ' "$report" && ! grep -q '^FAIL ' "$report"; then
    echo "PASS  $(basename "$pdf")"
  else
    echo "FAIL  $(basename "$pdf")"
    grep -v 'JAVA_TOOL_OPTIONS' "$report" | head -40
    status=1
  fi
done
exit "$status"
