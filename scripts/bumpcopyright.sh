#!/bin/bash
#
# This is the shell script for bumping the copyright year in all files
#
# This Source Code Form is subject to the terms of the Mozilla Public License,
# v. 2.0. If a copy of the MPL was not distributed with this file, You can
# obtain one at https://mozilla.org/MPL/2.0/.
#
# @package   phpMyFAQ
# @author    Florian Anderiasch <florian@phpmyfaq.de>
# @author    Thorsten Rinne <thorsten@phpmyfaq.de>
# @copyright 2012-2027 phpMyFAQ Team
# @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
# @link      https://www.phpmyfaq.de
# @since     2012-03-07

# Usage: scripts/bumpcopyright.sh [year]   (defaults to the current year)
#
# Bumps "@copyright 2012-2026 phpMyFAQ Team" to "2012-<year>" and turns single-year
# headers such as "@copyright 2026 phpMyFAQ Team" into "2026-<year>". Only lines that
# mention both "copyright" and "phpMyFAQ" are touched, so third-party notices stay as
# they are. Only files tracked by git are processed, which skips libs/ and node_modules/.

set -euo pipefail

year="${1:-$(date +%Y)}"
if [[ ! "${year}" =~ ^[0-9]{4}$ ]]; then
    echo "Invalid year '${year}', expected four digits, e.g. $(date +%Y)" >&2
    exit 1
fi

cd "$(git rev-parse --show-toplevel)"

# List of file extensions to process
extensions=("php" "ts" "js" "css" "scss" "html" "twig" "md" "sh" "conf")

pathspecs=()
for ext in "${extensions[@]}"; do
    pathspecs+=("*.${ext}")
done

# Files without a matching extension that carry a phpMyFAQ header
pathspecs+=("*.htaccess" "bin/*")

# The range separator is either a hyphen or an en dash (UTF-8 bytes \xe2\x80\x93).
git ls-files -z -- "${pathspecs[@]}" ':!:scripts/bumpcopyright.sh' \
    | YEAR="${year}" xargs -0 perl -pi -w -e '
        next unless /copyright/i && /phpmyfaq/i;
        my $y = $ENV{YEAR};
        s{(copyright\b[^0-9\n]{0,20})(\d{4})(-|\xe2\x80\x93)(\d{4})}{$4 < $y ? "$1$2$3$y" : "$1$2$3$4"}ie
            or s{(copyright\b[^0-9\n]{0,20})(\d{4})(?![0-9]|-|\xe2\x80\x93)}{$2 < $y ? "$1$2-$y" : "$1$2"}ie;
    '
