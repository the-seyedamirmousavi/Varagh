
throw 'Disabled: book publishing must use the official Varagh Studio task and signature flow.'

$tokenValue=(Get-Content -LiteralPath "$env:USERPROFILE\.varagh-studio\settings.properties" | Where-Object { $_ -match '^token=' }) -replace '^token=',''
if (!$tokenValue) { throw 'Missing Varagh Studio login' }
$headers=@{Authorization="Bearer $tokenValue";Accept='application/json'}
$base='https://varagh.m-id.ir/v1/publish'

$ErrorActionPreference='Stop'
$root='target/uniform'
$books=Get-Content -Raw "$root/inventory.json" | ConvertFrom-Json
function Read-Edition($id) {
 $record=Invoke-RestMethod "$base/books/$id" -Headers $headers -MaximumRedirection 0 -TimeoutSec 60
 if($record.id -ne $id -or $record.status -ne 'PUBLISHED'){throw 'Not a published title'}
 if($record.language -eq 'fa'){return $record.pdf}
 return $record.editions | Where-Object language -eq fa
}
$pending=0..($books.Count-1) | Where-Object {
 (Test-Path "$root/$_/verified.json") -and !(Test-Path "$root/$_/published.json")
} | Sort-Object { (Get-Item "$root/$_/book.pdf" -ErrorAction SilentlyContinue).Length }
foreach($n in $pending){
 $dir="$root/$n"
 if(!(Test-Path "$dir/verified.json") -or (Test-Path "$dir/published.json")){continue}
 try {
 $b=$books[$n]
 $id=[guid]$b.id
 $v=[int]$b.editionNumber
 $r=Get-Content -Raw "$dir/verified.json" | ConvertFrom-Json
 $pdf=Get-Item "$dir/book.pdf"
 if($id -ne $r.book -or $b.faPdf.sha256 -ne $r.old -or (Get-FileHash "$dir/fa.pdf").Hash -ne $r.old -or (Get-FileHash $pdf.FullName).Hash -ne $r.pdf){throw 'Mismatched artifacts'}
 if(!$r.original -and !(Test-Path "$dir/qc.json")){throw 'Missing review'}
 $manifest=Get-Content -Raw "$dir/contents.json" | ConvertFrom-Json
if($manifest.pdf -ne $r.pdf -or $manifest.entries.Count -ne $r.entries -or $manifest.pages -ne $r.pages){throw 'Contents mismatch'}
if(!$r.original){
 $qc=Get-Content -Raw "$dir/qc.json" | ConvertFrom-Json
 if($qc.paragraphs -lt 1 -or $qc.output -ne (Get-FileHash "$dir/reviewed.json").Hash){throw 'Review checksum mismatch'}
}
$live=Read-Edition $id
 if($live.sha256 -ne $r.pdf){
 if($live.sha256 -ne $r.old){throw 'Live PDF changed'}
 $archive="$base/books/$id/editions/$v/languages/fa/files"
 $available=(Invoke-RestMethod $archive -Headers $headers -MaximumRedirection 0 -TimeoutSec 40).files
 foreach($entry in @(@{name='book.pdf';file='fa.pdf'},@{name='contents.json';file='contents.json'})){
 $f=Get-Item "$dir/$($entry.file)"
 $sha=(Get-FileHash $f.FullName).Hash.ToLowerInvariant()
 if(!($available | Where-Object {$_.name -eq $entry.name -and $_.sha256 -eq $sha})){
 $a=Invoke-RestMethod "$archive/$($entry.name)/$sha" -Method Post -Headers $headers -MaximumRedirection 0 -Form @{file=$f} -TimeoutSec 180
 if($a.sha256 -ne $sha){throw 'Backup mismatch'}
 }
 }
 if((Read-Edition $id).sha256 -ne $r.old){throw 'Concurrent modification'}
 $url="$base/books/$id/content"
 $form=@{file=$pdf}
 if($b.language -ne 'fa'){$url="$base/books/$id/editions"
 $form.language='fa'
 if($live.title){$form.title=$live.title}}
 $null=Invoke-RestMethod $url -Method Post -Form $form -Headers $headers -TimeoutSec 200 -MaximumRedirection 0
 }
 $after=Read-Edition $id
 if($after.sha256 -ne $r.pdf -or $after.sizeBytes -ne $pdf.Length){throw 'New PDF not confirmed'}
 $after | ConvertTo-Json | Set-Content "$dir/published.json" -Encoding utf8
 "$n confirmed" | Add-Content "$root/publish.log"
 }catch{"$n $($_.Exception.Message) $(([string]$_.ErrorDetails.Message).Substring(0,[Math]::Min(150,([string]$_.ErrorDetails.Message).Length)))" | Add-Content "$root/publish.log"}
}



