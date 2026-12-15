#!/bin/sh
# Réécrit l'identité du système à partir des fichiers d'origine, après chaque passage d'apt : la version et le nom de
# code suivent ainsi les mises à niveau. ID, VERSION_ID et VERSION_CODENAME, dont dépend apt, ne sont pas changés.
name="ITIL-AGENTIC-MANAGER" repo=https://github.com/optimiumnexusllc/itil-agentic-manager
write() { cmp -s "$1.itil-neuf" "$1" && rm -f "$1.itil-neuf" || { chmod 644 "$1.itil-neuf"; mv -f "$1.itil-neuf" "$1"; }; }
if [ -L /etc/os-release.itil-orig ] || [ -f /etc/os-release.itil-orig ]; then
  {
    grep -Ev '^(NAME|PRETTY_NAME|HOME_URL|SUPPORT_URL|BUG_REPORT_URL|DOCUMENTATION_URL|ANSI_COLOR|LOGO|PRIVACY_POLICY_URL)=' /usr/lib/os-release
    printf '%s\n' "NAME=\"$name\"" "PRETTY_NAME=\"$name\"" 'ANSI_COLOR="1;36"' "HOME_URL=\"$repo\"" "SUPPORT_URL=\"$repo/issues\"" "BUG_REPORT_URL=\"$repo/issues\""
  } > /etc/os-release.itil-neuf && write /etc/os-release
fi
if [ -f /etc/lsb-release.itil-orig ]; then
  sed "s|^DISTRIB_DESCRIPTION=.*|DISTRIB_DESCRIPTION=\"$name\"|" /etc/lsb-release.itil-orig > /etc/lsb-release.itil-neuf && write /etc/lsb-release
fi
exit 0
