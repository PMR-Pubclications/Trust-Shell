# Installs the disclosed CPU miner (cpuminer) for this device on Windows.
# winget has no official cpuminer package; this builds/downloads is out of scope here, so
# this script only checks whether minerd.exe is already on PATH and tells you where to get it.
$exe = Get-Command minerd.exe -ErrorAction SilentlyContinue
if ($exe) {
  Write-Host "minerd.exe already on PATH: $($exe.Source)"
  exit 0
}
Write-Host "minerd.exe not found. Build from https://github.com/tpruvot/cpuminer-multi (releases include a Windows binary) and put minerd.exe on PATH."
exit 1
