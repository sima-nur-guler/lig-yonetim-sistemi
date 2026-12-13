<?php
$host = "localhost";
$port = "5432";
$dbname = "lig_sistemi_db";
$user = "postgres";
$password = "5437";

try {
    $dsn = "pgsql:host=$host;port=$port;dbname=$dbname;";
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("<div style='font-family:sans-serif; padding:20px; background:#fee2e2; color:#991b1b; border-radius:8px; margin:20px;'>
            <strong>Veritabanı Bağlantı Hatası:</strong> " . htmlspecialchars($e->getMessage()) . "
         </div>");
}
function pgHataMesaji(PDOException $e): string {
    $msg = $e->getMessage();
    if (preg_match('/ERROR:\s*(.+?)(?:\n|CONTEXT:|$)/u', $msg, $eslesme)) {
        return trim($eslesme[1]);
    }
    return $msg;
}
?>