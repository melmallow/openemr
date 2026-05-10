<?php

$_SERVER["HTTP_HOST"] = "localhost";
$_GET["site"] = "default";
$ignoreAuth = true;
$sessionAllowWrite = true;
require_once "/var/www/localhost/htdocs/openemr/interface/globals.php";
$res = sqlStatement("SELECT * FROM oauth_clients WHERE client_id = ?", ["b8__rqR4Q7mV4km2ZJc9I-7HoD3JuJ2W-WG7spYtocU"]);
$row = sqlFetchArray($res);
if ($row) {
    foreach ($row as $k => $v) {
        if (!is_numeric($k)) {
            echo "$k = $v\n";
        }
    }
}
