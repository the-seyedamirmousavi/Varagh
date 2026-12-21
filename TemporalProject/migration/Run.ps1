throw 'Disabled: book processing must be claimed, reviewed, signed and published through the Varagh Studio task queue.'

$ErrorActionPreference='Stop'
Set-Location "$PSScriptRoot/.."
$cp="target/classes;target/uniform;$( (Get-Content -Raw target/runtime-classpath.txt).Trim() )"
$bin="$env:USERPROFILE\.jdks\openjdk-26.0.2.1\bin"

$root="target/uniform"
$lock=[IO.File]::Open("$PWD/$root/job.lock",'OpenOrCreate','ReadWrite','None')
try{
& "$bin\javac.exe" -encoding UTF-8 -cp $cp -d $root migration/Standardize.java migration/Rebuild.java
if($LASTEXITCODE){throw 'Compilation failed'}
function Start-Stage($stage){
 Start-Process -FilePath "$bin\java.exe" -WindowStyle Hidden -PassThru -ArgumentList "-Xmx1600m -Dstdout.encoding=UTF-8 -cp `"$cp`" com.example.temporal.operations.Standardize $stage" -RedirectStandardOutput "$root/$stage.log" -RedirectStandardError "$root/$stage.err"
}
$review=Start-Stage translated
$native=Start-Stage native
do{
 & "$PSScriptRoot/Publish.ps1"
 if($review.HasExited -and $native.HasExited){break}
 Start-Sleep -Seconds 30
}while($true)
& "$PSScriptRoot/Publish.ps1"
}finally{$lock.Dispose()}

