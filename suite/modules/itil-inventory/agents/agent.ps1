<#
Agent d'inventaire d'ITIL-AGENTIC-MANAGER pour Windows (PowerShell 5.1 ou plus récent).
Relève le matériel, le système et les logiciels installés ; n'exécute rien à distance et n'ouvre aucun port.

  powershell -ExecutionPolicy Bypass -File agent.ps1 install <adresse> <clé d'installation>
  powershell -ExecutionPolicy Bypass -File agent.ps1 run | print | remove
#>
param([string]$Action = 'help', [string]$Url = '', [string]$Key = '')
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$Version = '1.0'
$Dir = Join-Path $env:ProgramData 'ItilAgent'
$Conf = Join-Path $Dir 'agent.json'
$Task = 'ITIL Agent'
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

function Get-Machine { (Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Cryptography').MachineGuid }

function Get-Software {
    $roots = @('HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*', 'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*')
    # Logiciels installés pour une seule personne : profils ouverts au moment du relevé
    $roots += @(Get-ChildItem 'Registry::HKEY_USERS' -ErrorAction SilentlyContinue | Where-Object { $_.PSChildName -match '^S-1-5-21-[\d-]+$' } | ForEach-Object { "Registry::HKEY_USERS\$($_.PSChildName)\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*" })
    $seen = @{}
    foreach ($r in $roots) {
        foreach ($p in @(Get-ItemProperty $r -ErrorAction SilentlyContinue)) {
            $name = [string]$p.PSObject.Properties['DisplayName'].Value
            if (-not $name -or $p.PSObject.Properties['SystemComponent'].Value -eq 1 -or $p.PSObject.Properties['ParentKeyName'].Value) { continue }
            $row = @($name.Trim(), ([string]$p.PSObject.Properties['DisplayVersion'].Value).Trim(), ([string]$p.PSObject.Properties['Publisher'].Value).Trim())
            $seen[($row -join "`t")] = $row
        }
    }
    # Sans passer les lignes dans le pipeline : PowerShell 5.1 les emballerait et le JSON ne serait plus une liste
    $rows = New-Object System.Collections.ArrayList
    foreach ($k in @($seen.Keys | Sort-Object)) { [void]$rows.Add([string[]]$seen[$k]) }
    , $rows.ToArray()
}

function Get-Report {
    $cs = Get-CimInstance Win32_ComputerSystem; $bios = Get-CimInstance Win32_BIOS; $os = Get-CimInstance Win32_OperatingSystem; $cpu = @(Get-CimInstance Win32_Processor)
    $chassis = @((Get-CimInstance Win32_SystemEnclosure).ChassisTypes)[0]
    $nics = @(); $main = ''
    foreach ($n in @(Get-CimInstance Win32_NetworkAdapterConfiguration -Filter 'IPEnabled = TRUE')) {
        $ips = @(); for ($i = 0; $i -lt @($n.IPAddress).Count; $i++) { if ($n.IPAddress[$i] -match '^\d+\.\d+\.\d+\.\d+$') { $ips += "$($n.IPAddress[$i])/$($n.IPSubnet[$i])" } }
        if ($n.DefaultIPGateway -and $ips.Count -and -not $main) { $main = ($ips[0] -split '/')[0] }
        $nics += @{ name = [string]$n.Description; mac = ([string]$n.MACAddress).ToLower(); ips = $ips }
    }
    if (-not $main -and $nics.Count -and $nics[0].ips.Count) { $main = ($nics[0].ips[0] -split '/')[0] }
    $virt = 'none'
    if ("$($cs.Manufacturer) $($cs.Model)" -match 'VMware|Virtual Machine|VirtualBox|KVM|QEMU|Xen|Nutanix|Proxmox') { $virt = ([string]$cs.Model).ToLower() }
    $name = $cs.DNSHostName; if ($cs.PartOfDomain) { $name = "$name.$($cs.Domain)" }
    [ordered]@{
        action = 'report'; agent = $Version; platform = 'windows'; machine_id = Get-Machine; ip = $main; user = [string]$cs.UserName
        os = @{ id = 'windows'; name = ([string]$os.Caption).Trim(); version = [string]$os.BuildNumber }
        hardware = @{ name = $name; serial = ([string]$bios.SerialNumber).Trim(); vendor = ([string]$cs.Manufacturer).Trim(); model = ([string]$cs.Model).Trim(); chassis = [int]$chassis; virt = $virt; cpu = ([string]$cpu[0].Name).Trim(); cpu_count = [int]$cs.NumberOfLogicalProcessors; ram_mb = [int]($cs.TotalPhysicalMemory / 1MB); interfaces = $nics }
        software = Get-Software
    }
}

function Send-Message($Address, $Token, $Body) {
    $bytes = [Text.Encoding]::UTF8.GetBytes((ConvertTo-Json $Body -Depth 6 -Compress))
    try { $r = Invoke-RestMethod -Uri $Address -Method Post -Body $bytes -ContentType 'application/json; charset=utf-8' -Headers @{ 'X-Token' = $Token } -TimeoutSec 300 }
    catch { $why = $_.ErrorDetails.Message; if (-not $why) { $why = $_.Exception.Message }; throw "envoi refusé : $why" }
    if (-not $r.ok) { throw "envoi refusé : $($r.error)" }
    $r.data
}

function Invoke-Run {
    if (-not (Test-Path $Conf)) { throw 'configuration absente, lancez « install »' }
    $c = Get-Content $Conf -Raw | ConvertFrom-Json
    [void](Send-Message $c.url $c.token (Get-Report)); 'itil-agent : relevé envoyé'
}

function Assert-Admin {
    if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'à lancer en tant qu''administrateur' }
}

switch ($Action) {
    'install' {
        Assert-Admin
        if ($Url -notmatch '^https?://') { throw 'adresse attendue : https://…' }
        if ($Key -notmatch '^[0-9a-f]{48}$') { throw 'clé d''installation invalide' }
        $r = Send-Message $Url $Key @{ action = 'enroll'; machine_id = Get-Machine; name = $env:COMPUTERNAME; platform = 'windows' }
        New-Item -ItemType Directory -Force $Dir | Out-Null
        # Le jeton n'est lisible que par le système et les administrateurs
        icacls $Dir /inheritance:r /grant '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
        $target = Join-Path $Dir 'agent.ps1'; if ($PSCommandPath -ne $target) { Copy-Item $PSCommandPath $target -Force }
        @{ url = $Url; token = $r.token } | ConvertTo-Json | Set-Content $Conf -Encoding UTF8
        $do = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$target`" run"
        $when = New-ScheduledTaskTrigger -Daily -At 9am -RandomDelay (New-TimeSpan -Hours 4)
        $how = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 20)
        Register-ScheduledTask -TaskName $Task -Action $do -Trigger $when -Settings $how -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
        Invoke-Run
    }
    'run' { Invoke-Run }
    'print' { ConvertTo-Json (Get-Report) -Depth 6 -Compress }
    'remove' { Assert-Admin; Unregister-ScheduledTask -TaskName $Task -Confirm:$false -ErrorAction SilentlyContinue; Remove-Item $Dir -Recurse -Force -ErrorAction SilentlyContinue; 'itil-agent : retiré' }
    default { 'Usage : agent.ps1 install <adresse> <clé> | run | print | remove'; exit 2 }
}
