<?php

date_default_timezone_set("America/Sao_Paulo");

if (getenv("VERCEL") === "1") {

    // ===== TI DB CLOUD (VERCEL) =====

    $host = getenv("TIDB_HOST");
    $usuario = getenv("TIDB_USER");
    $senha = getenv("TIDB_PASSWORD");
    $banco = getenv("TIDB_DATABASE");
    $port = (int) (getenv("TIDB_PORT") ?: 4000);

    $certificado = __DIR__ . "/certificados/ca.pem";

    mysqli_report(MYSQLI_REPORT_OFF);

    $conn = mysqli_init();

    $conn->ssl_set(null, null, $certificado, null, null);

    if (defined("MYSQLI_OPT_SSL_VERIFY_SERVER_CERT")) {
        $conn->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true);
    }

    $conectou = $conn->real_connect(
        $host,
        $usuario,
        $senha,
        $banco,
        $port,
        null,
        MYSQLI_CLIENT_SSL
    );

} else {

    // ===== XAMPP LOCAL =====

    $host = "localhost";
    $usuario = "root";
    $senha = "";
    $banco = "silenthelp_migracao";

    mysqli_report(MYSQLI_REPORT_OFF);

    $conn = new mysqli($host, $usuario, $senha, $banco);

    $conectou = !$conn->connect_error;
}

if (!$conectou) {
    error_log("Erro de conexão SilentHelp: " . mysqli_connect_error());
    die("Não foi possível conectar ao banco de dados.");
}

$conn->set_charset("utf8mb4");

$conn->query("SET time_zone = '-03:00'");

?>