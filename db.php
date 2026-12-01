<?php

$host = "sql302.infinityfree.com";
$usuario = "if0_43228038";
$senha = "Edgar4865";
$banco = "if0_43228038_SH";

$conn = new mysqli($host, $usuario, $senha, $banco);

if ($conn->connect_error) {
    die("Erro na conexão com o banco de dados.");
}

$conn->set_charset("utf8mb4");

// Padroniza todas as consultas TIMESTAMP no fuso de Brasília (UTC-03:00).
date_default_timezone_set("America/Sao_Paulo");
$conn->query("SET time_zone = '-03:00'");

?>
