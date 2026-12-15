# shellcheck shell=bash disable=SC2016
# Invite de commandes ITIL-AGENTIC-MANAGER, pour bash interactif.
# Une invite déjà personnalisée n'est pas touchée. Pour revenir à celle du système : touch ~/.no-itil-prompt
if [ -n "${BASH_VERSION:-}" ] && [ -n "${PS1:-}" ] && [ ! -e "$HOME/.no-itil-prompt" ]; then
  __itil_prompt() {
    local rc=$? mark='❯' color=80
    [ "$TERM" != linux ] || mark='>'
    [ "$rc" -eq 0 ] || color=210
    [ "$EUID" -ne 0 ] || mark='#'
    case "$PS1" in
      "${__itil_ps1:-}"|'\s-\v\$ '|*'\u@\h:\w'*|'\h:\w\$ '*)
        # ~/.bashrc s'exécute après ce fichier : l'invite est donc posée à l'affichage
        PS1='\[\e]0;\u@\h \w\a\]\[\e[38;5;215m\]●\[\e[0m\] \[\e[1m\]\h\[\e[0m\] \[\e[38;5;109m\]\w\[\e[0m\] '"\[\e[38;5;${color}m\]$mark\[\e[0m\] "
        __itil_ps1=$PS1 ;;
    esac
    return "$rc"
  }
  case ";${PROMPT_COMMAND:-};" in *__itil_prompt*) ;; *) PROMPT_COMMAND="__itil_prompt${PROMPT_COMMAND:+;$PROMPT_COMMAND}" ;; esac
  complete -W "up down restart status logs image backup restore update rollback extension ai discovery os rebuild reset-password help" itil
fi
