<?php
$ch = curl_init("https://api.ipify.org");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);

$result = curl_exec($ch);

header('Content-Type: text/plain');

if ($result === false) {
    http_response_code(502);
    echo curl_error($ch);
} else {
    echo $result;
}

curl_close($ch);
?>
