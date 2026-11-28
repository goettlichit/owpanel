# shellcheck shell=bash
# Helpers for site-inventory (milestone 5.1b). Sourced after common.sh,
# never executed.

# Number and bytes of all files below a directory, symlinks counted with the
# length of their target as rsync keeps them, folders left out. Prints
# "<files> <bytes>".
# Usage: owp_inventory_files <dir>
owp_inventory_files() {
  find "$1" -xdev \( -type f -o -type l \) -printf '%s\n' \
    | awk '{ files++; bytes += $1 } END { printf "%d %d\n", files, bytes }'
}

# A name as lowercase hex, so table names need no escaping in JSON.
# Usage: owp_hex <string>
owp_hex() {
  printf '%s' "$1" | od -An -v -tx1 | tr -d ' \n'
}

# The bytes of a hex string, the reverse of owp_hex.
# Usage: owp_unhex <hex>
owp_unhex() {
  local hex="$1" out="" i
  [[ "$hex" =~ ^([0-9a-f]{2})+$ ]] || return 1
  for ((i = 0; i < ${#hex}; i += 2)); do
    out+="\\x${hex:i:2}"
  done
  printf '%b' "$out"
}
