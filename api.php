<?php

session_start();
header("Content-Type: application/json; charset=utf-8");
date_default_timezone_set("America/Sao_Paulo");

require_once __DIR__ . "/db.php";

function out($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function input()
{
    $raw = file_get_contents("php://input");
    $json = json_decode($raw, true);

    if (is_array($json)) {
        return $json;
    }

    return $_POST;
}

function uid()
{
    return !empty($_SESSION["usuario_id"])
        ? (int) $_SESSION["usuario_id"]
        : 0;
}

/**
 * Garante a coluna usada para associar um alerta ao responsável que assumiu
 * o atendimento. Algumas instalações antigas do banco ainda não possuem
 * essa coluna, causando "Unknown column responsavel_id".
 */
function ensureResponsavelIdColumn()
{
    global $conn;

    $check = $conn->query("SHOW COLUMNS FROM alerts LIKE 'responsavel_id'");
    if (!$check) {
        throw new Exception("Não foi possível verificar a estrutura da tabela alerts: " . $conn->error);
    }

    $existe = $check->num_rows > 0;
    $check->free();

    if ($existe) {
        return;
    }

    if (!$conn->query("ALTER TABLE alerts ADD COLUMN responsavel_id INT NULL DEFAULT NULL")) {
        // Outra requisição pode ter criado a coluna simultaneamente.
        $recheck = $conn->query("SHOW COLUMNS FROM alerts LIKE 'responsavel_id'");
        $foiCriadaPorOutraRequisicao = $recheck && $recheck->num_rows > 0;
        if ($recheck) {
            $recheck->free();
        }

        if (!$foiCriadaPorOutraRequisicao) {
            throw new Exception(
                "A tabela alerts precisa da coluna responsavel_id e o banco não permitiu criá-la automaticamente. " .
                "Execute no phpMyAdmin: ALTER TABLE alerts ADD COLUMN responsavel_id INT NULL DEFAULT NULL; " .
                "Detalhe: " . $conn->error
            );
        }
    }
}

function needUser()
{
    if (!uid()) {
        out([
            "ok" => false,
            "message" => "Sessão expirada."
        ], 401);
    }

    global $conn;
    $id = uid();
    $stmt = $conn->prepare("SELECT account_status FROM users WHERE id = ? LIMIT 1");
    if (!$stmt) {
        throw new Exception($conn->error);
    }

    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->bind_result($statusConta);
    $encontrado = $stmt->fetch();
    $stmt->close();

    if (!$encontrado || !in_array(strtolower(trim((string) $statusConta)), ["active", "ativo", "ativa", "1"], true)) {
        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(session_name(), "", time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
        }
        session_destroy();
        out([
            "ok" => false,
            "message" => "Esta conta está inativa. Entre em contato com a administração."
        ], 403);
    }
}

function needAdmin()
{
    needUser();

    global $conn;

    $id = uid();

    $stmt = $conn->prepare("SELECT type FROM users WHERE id = ? LIMIT 1");
    if (!$stmt) {
        throw new Exception($conn->error);
    }

    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->bind_result($tipo);

    if (!$stmt->fetch() || $tipo !== "admin") {
        $stmt->close();
        out([
            "ok" => false,
            "message" => "Acesso negado."
        ], 403);
    }

    $stmt->close();
}

$action = $_GET["action"] ?? "";
$d = input();

try {

    switch ($action) {

        case "battery_update":
            needUser();
            $nivel = filter_var($d["level"] ?? null, FILTER_VALIDATE_INT);
            if ($nivel === false || $nivel < 0 || $nivel > 100) {
                out(["ok" => false, "message" => "Nível de bateria inválido."], 400);
            }
            $usuarioId = uid();
            $stmt = $conn->prepare("INSERT INTO settings (user_id, setting_key, setting_value) VALUES (?, 'battery_level', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            if (!$stmt)
                throw new Exception($conn->error);
            $valor = (string) $nivel;
            $stmt->bind_param("is", $usuarioId, $valor);
            $stmt->execute();
            $stmt->close();
            $agora = date('Y-m-d H:i:s');
            $stmt = $conn->prepare("INSERT INTO settings (user_id, setting_key, setting_value) VALUES (?, 'battery_updated_at', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->bind_param("is", $usuarioId, $agora);
            $stmt->execute();
            $stmt->close();
            out(["ok" => true, "level" => $nivel]);

        case "responsible_battery":
            needUser();
            $responsavelId = uid();
            $stmt = $conn->prepare("SELECT u.id FROM responsible_links rl INNER JOIN users u ON u.id = rl.protected_user_id WHERE rl.responsible_user_id = ? AND rl.status = 'active' LIMIT 1");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->bind_param("i", $responsavelId);
            $stmt->execute();
            $stmt->bind_result($protegidoId);
            if (!$stmt->fetch()) {
                $stmt->close();
                out(["ok" => true, "level" => null, "updated_at" => null]);
            }
            $stmt->close();
            $stmt = $conn->prepare("SELECT setting_key, setting_value FROM settings WHERE user_id = ? AND setting_key IN ('battery_level','battery_updated_at')");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->bind_param("i", $protegidoId);
            $stmt->execute();
            $result = $stmt->get_result();
            $vals = [];
            while ($row = $result->fetch_assoc())
                $vals[$row['setting_key']] = $row['setting_value'];
            $stmt->close();
            $level = isset($vals['battery_level']) ? (int) $vals['battery_level'] : null;
            $updated = $vals['battery_updated_at'] ?? null;
            // Leituras com mais de 10 minutos são consideradas desatualizadas.
            $fresh = $updated && (time() - strtotime($updated) <= 600);
            out(["ok" => true, "level" => ($fresh ? $level : null), "updated_at" => $updated, "stale" => !$fresh]);

        /* =========================
           CADASTRO
        ========================= */
        case "register":

            $nome = trim($d["nome"] ?? "");
            $email = strtolower(trim($d["email"] ?? ""));
            $telefone = trim($d["telefone"] ?? "");
            $senha = $d["senha"] ?? "";
            $tipo = $d["tipo"] ?? "protegida";

            $codigoInformado = strtoupper(
                trim($d["codigoConvite"] ?? "")
            );

            $contatoEmergencia = trim(
                $d["contatoEmergencia"] ?? ""
            );

            $telefoneEmergencia = trim(
                $d["telefoneEmergencia"] ?? ""
            );

            $relacao = trim($d["relacao"] ?? "");

            // 1. Validar os dados básicos
            if (
                !$nome ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                strlen($senha) < 6
            ) {
                out([
                    "ok" => false,
                    "message" => "Verifique os dados do cadastro."
                ], 422);
            }

            // Cadastro público não pode criar administradores
            if (!in_array($tipo, ["protegida", "responsavel"], true)) {
                out([
                    "ok" => false,
                    "message" => "Tipo de conta inválido."
                ], 422);
            }

            if ($tipo === "responsavel" && (!$codigoInformado || !$relacao)) {
                out([
                    "ok" => false,
                    "message" => "Informe o código e sua relação com a pessoa protegida."
                ], 422);
            }

            // 2. Verificar se o e-mail já existe
            $stmt = $conn->prepare("
        SELECT id
        FROM users
        WHERE email = ?
        LIMIT 1
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->store_result();

            $emailExiste = $stmt->num_rows > 0;

            $stmt->close();

            if ($emailExiste) {
                out([
                    "ok" => false,
                    "message" => "Este e-mail já está cadastrado."
                ], 409);
            }

            // 3. Se for responsável, localizar a pessoa protegida
            $protegidoId = 0;

            if ($tipo === "responsavel") {

                $stmt = $conn->prepare("
            SELECT id
            FROM users
            WHERE invite_code = ?
              AND type = 'protegida'
            LIMIT 1
        ");

                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                $stmt->bind_param("s", $codigoInformado);
                $stmt->execute();
                $stmt->bind_result($protegidoIdBanco);

                if (!$stmt->fetch()) {
                    $stmt->close();

                    out([
                        "ok" => false,
                        "message" => "Código inválido. Confira o código da pessoa protegida."
                    ], 422);
                }

                $protegidoId = (int) $protegidoIdBanco;
                $stmt->close();
            }

            // 4. Gerar um código exclusivo para uma nova pessoa protegida
            $codigoGerado = null;

            if ($tipo === "protegida") {

                do {
                    $codigoGerado = "SH" .
                        strtoupper(bin2hex(random_bytes(4)));

                    $stmt = $conn->prepare("
                SELECT id
                FROM users
                WHERE invite_code = ?
                LIMIT 1
            ");

                    if (!$stmt) {
                        throw new Exception($conn->error);
                    }

                    $stmt->bind_param("s", $codigoGerado);
                    $stmt->execute();
                    $stmt->store_result();

                    $codigoExiste = $stmt->num_rows > 0;

                    $stmt->close();

                } while ($codigoExiste);
            }

            // 5. Criar a conta e, se necessário, o vínculo
            $senhaHash = password_hash($senha, PASSWORD_DEFAULT);

            $codigoBanco = $tipo === "protegida"
                ? $codigoGerado
                : null;

            $conn->begin_transaction();

            try {

                $stmt = $conn->prepare("
            INSERT INTO users (
                type,
                name,
                email,
                phone,
                password_hash,
                invite_code,
                emergency_contact,
                emergency_phone,
                relationship
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                $stmt->bind_param(
                    "sssssssss",
                    $tipo,
                    $nome,
                    $email,
                    $telefone,
                    $senhaHash,
                    $codigoBanco,
                    $contatoEmergencia,
                    $telefoneEmergencia,
                    $relacao
                );

                if (!$stmt->execute()) {
                    throw new Exception($stmt->error);
                }

                $novoUsuarioId = (int) $conn->insert_id;
                $stmt->close();

                // Se a conta for de responsável, salvar o vínculo
                if ($tipo === "responsavel") {

                    $stmt = $conn->prepare("
                INSERT INTO responsible_links (
                    protected_user_id,
                    responsible_user_id,
                    relationship,
                    status
                )
                VALUES (?, ?, ?, 'active')
            ");

                    if (!$stmt) {
                        throw new Exception($conn->error);
                    }

                    $stmt->bind_param(
                        "iis",
                        $protegidoId,
                        $novoUsuarioId,
                        $relacao
                    );

                    if (!$stmt->execute()) {
                        throw new Exception($stmt->error);
                    }

                    $stmt->close();
                }

                $conn->commit();

            } catch (Throwable $e) {

                $conn->rollback();

                error_log("Erro no cadastro SilentHelp: " . $e->getMessage());

                out([
                    "ok" => false,
                    "message" => "Não foi possível concluir o cadastro. Tente novamente."
                ], 500);
            }

            // 6. Iniciar sessão
            session_regenerate_id(true);

            $_SESSION["usuario_id"] = $novoUsuarioId;
            $_SESSION["usuario_tipo"] = $tipo;
            $_SESSION["nome"] = $nome;

            // 7. Retornar os dados para o frontend
            $resposta = [
                "ok" => true,
                "user" => [
                    "id" => $novoUsuarioId,
                    "nome" => $nome,
                    "email" => $email,
                    "telefone" => $telefone,
                    "tipo" => $tipo
                ]
            ];

            // O código só é devolvido ao criar a conta protegida
            if ($tipo === "protegida") {
                $resposta["codigoConvite"] = $codigoGerado;
            }

            out($resposta);


        /* =========================
           LOGIN
        ========================= */
        case "login":

            $email = strtolower(trim($d["email"] ?? ""));
            $senha = $d["senha"] ?? "";

            $stmt = $conn->prepare("
        SELECT id, name, email, phone, password_hash, type, account_status
        FROM users
        WHERE email = ?
        LIMIT 1
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("s", $email);

            $stmt->execute();

            $stmt->bind_result(
                $id,
                $nome,
                $emailBanco,
                $telefone,
                $senhaBanco,
                $tipo,
                $statusConta
            );

            if (!$stmt->fetch()) {
                $stmt->close();

                out([
                    "ok" => false,
                    "message" => "E-mail ou senha incorretos."
                ], 401);
            }

            $stmt->close();

            if (!password_verify($senha, $senhaBanco)) {
                out([
                    "ok" => false,
                    "message" => "E-mail ou senha incorretos."
                ], 401);
            }

            if (!in_array(strtolower(trim((string) $statusConta)), ["active", "ativo", "ativa", "1"], true)) {
                out(["ok" => false, "message" => "Sua conta está inativa. Entre em contato com a administração."], 403);
            }

            session_regenerate_id(true);

            $_SESSION["usuario_id"] = (int) $id;
            $_SESSION["usuario_tipo"] = $tipo;
            $_SESSION["nome"] = $nome;

            out([
                "ok" => true,
                "user" => [
                    "id" => (int) $id,
                    "nome" => $nome,
                    "email" => $emailBanco,
                    "telefone" => $telefone,
                    "tipo" => $tipo
                ]
            ]);


        /* =========================
           LOGIN ADMIN
        ========================= */
        case "admin_login":

            $email = strtolower(trim($d["email"] ?? ""));
            $senha = $d["senha"] ?? "";

            $stmt = $conn->prepare("\n
            SELECT id, name, email, phone, password_hash, type, account_status\n
            FROM users\n
            WHERE email = ?\n
            AND type = 'admin'\n
            LIMIT 1\n            ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("s", $email);
            $stmt->execute();
            $stmt->bind_result(
                $id,
                $nome,
                $emailBanco,
                $telefone,
                $senhaBanco,
                $tipo,
                $statusConta
            );

            if (!$stmt->fetch()) {
                $stmt->close();
                out([
                    "ok" => false,
                    "message" => "Credenciais administrativas inválidas."
                ], 401);
            }

            $stmt->close();

            if (!password_verify($senha, $senhaBanco)) {
                out([
                    "ok" => false,
                    "message" => "Credenciais administrativas inválidas."
                ], 401);
            }

            if (!in_array(strtolower(trim((string) $statusConta)), ["active", "ativo", "ativa", "1"], true)) {
                out(["ok" => false, "message" => "Conta administrativa inativa."], 403);
            }

            session_regenerate_id(true);
            $_SESSION["usuario_id"] = (int) $id;
            $_SESSION["usuario_tipo"] = "admin";
            $_SESSION["nome"] = $nome;

            out([
                "ok" => true,
                "user" => [
                    "id" => (int) $id,
                    "nome" => $nome,
                    "email" => $emailBanco,
                    "telefone" => $telefone,
                    "tipo" => "admin"
                ]
            ]);

        /* =========================
        STATUS DO ALERTA (PARA O PROTEGIDO)
        ========================= */
        case "status_alerta":
            needUser();
            ensureResponsavelIdColumn();
            $alertaId = (int) ($d["alerta_id"] ?? $_GET["alerta_id"] ?? 0);

            if ($alertaId <= 0) {
                out(["ok" => false, "message" => "ID inválido."], 400);
            }

            $stmt = $conn->prepare("
                SELECT a.status, u.name as responsavel_nome
                FROM alerts a
                LEFT JOIN users u ON u.id = a.responsavel_id
                WHERE a.id = ?
                LIMIT 1
            ");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->bind_param("i", $alertaId);
            $stmt->execute();
            $stmt->bind_result($statusAlerta, $nomeResponsavel);
            if (!$stmt->fetch()) {
                $stmt->close();
                out(["ok" => false, "message" => "Alerta não encontrado."], 404);
            }
            $stmt->close();

            out([
                "ok" => true,
                "status" => $statusAlerta,
                "responsavel_nome" => $nomeResponsavel ?? "Responsável"
            ]);


        /* =========================
           LOGOUT
        ========================= */
        case "logout":

            session_unset();
            session_destroy();

            out(["ok" => true]);


        /* =========================
           DADOS INICIAIS DO USUÁRIO
        ========================= */
        case "bootstrap":

            needUser();
            $id = uid();

            $stmt = $conn->prepare("\n                SELECT id, name, email, phone, type\n                FROM users\n                WHERE id = ?\n                LIMIT 1\n            ");
            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->bind_result($uidBanco, $nome, $email, $telefone, $tipo);

            if (!$stmt->fetch()) {
                $stmt->close();
                out(["ok" => false, "message" => "Usuário não encontrado."], 404);
            }
            $stmt->close();

            $usuario = [
                "id" => (int) $uidBanco,
                "nome" => $nome,
                "email" => $email,
                "telefone" => $telefone,
                "tipo" => $tipo
            ];

            $contatos = [];
            $stmt = $conn->prepare("\n                SELECT id, name, phone, relationship, is_primary\n                FROM emergency_contacts\n                WHERE user_id = ?\n                ORDER BY is_primary DESC, name\n            ");
            if (!$stmt) {
                throw new Exception($conn->error);
            }
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->bind_result($cid, $cnome, $ctelefone, $crelacao, $cprincipal);

            while ($stmt->fetch()) {
                $contatos[] = [
                    "id" => (int) $cid,
                    "nome" => $cnome,
                    "telefone" => $ctelefone,
                    "relacao" => $crelacao,
                    "principal" => (int) $cprincipal
                ];
            }
            $stmt->close();

            $relatos = [];
            $stmt = $conn->prepare("\n                SELECT id, title, content, mood, entry_date, created_at\n                FROM diary_entries\n                WHERE user_id = ?\n                ORDER BY entry_date DESC, id DESC\n            ");
            if (!$stmt) {
                throw new Exception($conn->error);
            }
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->bind_result($rid, $titulo, $conteudo, $humor, $dataRelato, $criadoEm);

            while ($stmt->fetch()) {
                $relatos[] = [
                    "id" => (int) $rid,
                    "data" => $dataRelato,
                    "horario" => date("H:i", strtotime($criadoEm)),
                    "pessoa" => $titulo,
                    "local" => "",
                    "relato" => $conteudo,
                    "observacoes" => $humor
                ];
            }
            $stmt->close();

            // O SQL enviado não possui tabela de chat.
            // Retornamos lista vazia para não quebrar o frontend.
            $chat = [];

            out([
                "ok" => true,
                "user" => $usuario,
                "contatos" => $contatos,
                "relatos" => $relatos,
                "chat" => $chat
            ]);


        /* =========================
           CONTATOS DE EMERGÊNCIA
        ========================= */
        case "save_contacts":

            needUser();
            $items = $d["contatos"] ?? [];

            if (!is_array($items)) {
                out([
                    "ok" => false,
                    "message" => "Contatos inválidos."
                ], 422);
            }

            $id = uid();

            $conn->begin_transaction();

            try {
                $stmt = $conn->prepare("DELETE FROM emergency_contacts WHERE user_id = ?");
                if (!$stmt) {
                    throw new Exception($conn->error);
                }
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $stmt->close();

                $stmt = $conn->prepare("\n                    INSERT INTO emergency_contacts\n                    (user_id, name, phone, relationship, is_primary)\n                    VALUES (?, ?, ?, ?, ?)\n                ");
                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                foreach ($items as $contato) {
                    if (!empty($contato["nome"]) && !empty($contato["telefone"])) {
                        $nome = trim($contato["nome"]);
                        $telefone = trim($contato["telefone"]);
                        $relacao = trim($contato["relacao"] ?? "");
                        $principal = !empty($contato["principal"]) ? 1 : 0;

                        $stmt->bind_param(
                            "isssi",
                            $id,
                            $nome,
                            $telefone,
                            $relacao,
                            $principal
                        );
                        $stmt->execute();
                    }
                }

                $stmt->close();
                $conn->commit();

            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }

            out(["ok" => true]);


        /* =========================
           DIÁRIO
        ========================= */
        case "save_diary":

            needUser();

            $id = uid();
            $data = $d["data"] ?? date("Y-m-d");
            $pessoa = trim($d["pessoa"] ?? $d["titulo"] ?? "");
            $relato = trim($d["relato"] ?? $d["conteudo"] ?? "");
            $observacoes = trim($d["observacoes"] ?? $d["humor"] ?? "");

            $stmt = $conn->prepare("\n                INSERT INTO diary_entries\n                (user_id, title, content, mood, entry_date)\n                VALUES (?, ?, ?, ?, ?)\n            ");
            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param(
                "issss",
                $id,
                $pessoa,
                $relato,
                $observacoes,
                $data
            );
            $stmt->execute();
            $novoId = $conn->insert_id;
            $stmt->close();

            out([
                "ok" => true,
                "id" => $novoId
            ]);


        case "delete_diary":

            needUser();

            $idRelato = (int) ($d["id"] ?? 0);
            $idUsuario = uid();

            $stmt = $conn->prepare("\n                DELETE FROM diary_entries\n                WHERE id = ?\n                AND user_id = ?\n            ");
            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("ii", $idRelato, $idUsuario);
            $stmt->execute();
            $stmt->close();

            out(["ok" => true]);


        /* =========================
   ALERTA
========================= */
        case "create_alert":

            needUser();

            $idUsuario = uid();

            $tipo = trim($d["tipo"] ?? "emergencia");
            $titulo = trim($d["titulo"] ?? "Alerta de emergência");
            $descricao = trim($d["descricao"] ?? "");

            $latitude = $d["latitude"] ?? null;
            $longitude = $d["longitude"] ?? null;


            /*
             * O alerta deve ser registrado no banco mesmo se o vínculo
             * com o responsável estiver temporariamente ausente. A tela
             * do responsável só exibirá alertas de pessoas vinculadas.
             */

            /*
             * =====================================================
             * MONTAR MENSAGEM
             * =====================================================
             */

            $mensagem = $titulo;

            if ($descricao !== "") {
                $mensagem .= " - " . $descricao;
            }


            /*
             * =====================================================
             * SALVAR ALERTA
             * =====================================================
             */

            $stmt = $conn->prepare("
        INSERT INTO alerts
        (
            user_id,
            type,
            message,
            latitude,
            longitude,
            status
        )
        VALUES (?, ?, ?, ?, ?, 'open')
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $lat = $latitude !== null
                ? (float) $latitude
                : null;

            $lng = $longitude !== null
                ? (float) $longitude
                : null;

            // Strings preservam NULL quando a localização não foi obtida.
            // Tipos corretos: id inteiro, tipo/mensagem texto e coordenadas numéricas.
            // mysqli aceita NULL para coordenadas quando o navegador não forneceu GPS.
            $stmt->bind_param(
                "issdd",
                $idUsuario,
                $tipo,
                $mensagem,
                $lat,
                $lng
            );

            if (!$stmt->execute()) {

                $erro = $stmt->error;
                $stmt->close();

                throw new Exception(
                    "Erro ao registrar alerta: " . $erro
                );
            }

            $idAlerta = $conn->insert_id;

            $stmt->close();


            /*
             * =====================================================
             * RETORNO
             * =====================================================
             */

            out([
                "ok" => true,
                "id" => (int) $idAlerta,
                "status" => "open",
                "message" => "Alerta enviado ao responsável."
            ]);

        /* =========================
ALERTA DO RESPONSÁVEL
========================= */
        case "responsible_alert":

            needUser();

            $responsavelId = uid();


            /*
             * =====================================================
             * BUSCAR ALERTA DA PESSOA PROTEGIDA VINCULADA
             * =====================================================
             */

            $stmt = $conn->prepare("
        SELECT
            a.id,
            a.user_id,
            a.type,
            a.message,
            a.status,
            a.latitude,
            a.longitude,
            a.created_at,
            u.name
        FROM alerts a

        INNER JOIN responsible_links rl
            ON rl.protected_user_id = a.user_id

        INNER JOIN users u
            ON u.id = a.user_id

        WHERE
            rl.responsible_user_id = ?
            AND rl.status = 'active'
            AND LOWER(TRIM(a.status)) IN ('open', 'aberto', 'aberta', 'attended', 'atendido', 'atendida', 'em_atendimento')

        ORDER BY CASE WHEN LOWER(a.status) IN ('open', 'aberto', 'aberta', 'pending', 'pendente') THEN 0 ELSE 1 END, a.id DESC

        LIMIT 1
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param(
                "i",
                $responsavelId
            );

            $stmt->execute();

            $stmt->bind_result(
                $alertaId,
                $usuarioId,
                $tipo,
                $mensagem,
                $status,
                $latitude,
                $longitude,
                $criadoEm,
                $nomeUsuario
            );


            /*
             * =====================================================
             * NENHUM ALERTA
             * =====================================================
             */

            if (!$stmt->fetch()) {

                $stmt->close();

                out([
                    "ok" => true,
                    "alerta" => null
                ]);
            }


            $stmt->close();


            /*
             * =====================================================
             * RETORNAR ALERTA
             * =====================================================
             */

            out([
                "ok" => true,

                "alerta" => [
                    "id" => (int) $alertaId,
                    "usuario_id" => (int) $usuarioId,
                    "usuario_nome" => $nomeUsuario,
                    "tipo" => $tipo,
                    "mensagem" => $mensagem,
                    "status" => $status,
                    "latitude" => $latitude,
                    "longitude" => $longitude,
                    "timestamp" => strtotime($criadoEm) * 1000,
                    "localizacao" => (
                        $latitude !== null &&
                        $longitude !== null
                    )
                        ? "Compartilhada"
                        : "Não disponível"
                ]
            ]);


        case "attend_alert":

            needUser();
            ensureResponsavelIdColumn();

            $responsavelId = uid();
            $idAlerta = (int) ($d["id"] ?? 0);
            if ($idAlerta <= 0) {
                out(["ok" => false, "message" => "ID do alerta inválido."], 400);
            }

            // Confirma o vínculo e identifica a pessoa protegida antes de alterar o alerta.
            $stmt = $conn->prepare("
                SELECT a.user_id, a.status
                FROM alerts a
                INNER JOIN responsible_links rl ON rl.protected_user_id = a.user_id
                WHERE a.id = ? AND rl.responsible_user_id = ? AND rl.status = 'active'
                LIMIT 1
            ");
            if (!$stmt) throw new Exception($conn->error);
            $stmt->bind_param("ii", $idAlerta, $responsavelId);
            $stmt->execute();
            $stmt->bind_result($protegidoId, $statusAnterior);
            $encontrado = $stmt->fetch();
            $stmt->close();
            if (!$encontrado) {
                out(["ok" => false, "message" => "Alerta não encontrado ou sem vínculo ativo."], 404);
            }

            $statusAnteriorNormalizado = strtolower(trim((string)$statusAnterior));
            if (!in_array($statusAnteriorNormalizado, ['open','aberto','aberta','pending','pendente','attended','atendido','atendida','em_atendimento'], true)) {
                out(["ok" => false, "message" => "Este alerta não está mais disponível para acompanhamento."], 409);
            }

            // O status e o responsável ficam registrados no alerta que o protegido consulta.
            $stmt = $conn->prepare("UPDATE alerts SET status = 'em_atendimento', responsavel_id = ? WHERE id = ? AND user_id = ?");
            if (!$stmt) throw new Exception($conn->error);
            $stmt->bind_param("iii", $responsavelId, $idAlerta, $protegidoId);
            if (!$stmt->execute()) {
                $erro = $stmt->error; $stmt->close();
                throw new Exception("Não foi possível registrar o acompanhamento: " . $erro);
            }
            $stmt->close();

            // Evento independente: aparece como nova notificação mesmo que o alerta original já tenha sido lido.
            if (!$conn->query("CREATE TABLE IF NOT EXISTS protected_notifications (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                alert_id INT NOT NULL,
                notification_type VARCHAR(40) NOT NULL,
                title VARCHAR(180) NOT NULL,
                message VARCHAR(500) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                read_at DATETIME NULL,
                UNIQUE KEY uq_protected_alert_notification (user_id, alert_id, notification_type),
                KEY idx_protected_notifications_unread (user_id, read_at, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
                throw new Exception("Não foi possível preparar as notificações: " . $conn->error);
            }

            $stmt = $conn->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
            $stmt->bind_param("i", $responsavelId);
            $stmt->execute();
            $stmt->bind_result($nomeResponsavelNotificacao);
            $stmt->fetch();
            $stmt->close();
            $nomeResponsavelNotificacao = $nomeResponsavelNotificacao ?: "Seu responsável";
            $tituloNotificacao = "Seu responsável está acompanhando";
            $mensagemNotificacao = $nomeResponsavelNotificacao . " confirmou que está acompanhando seu alerta.";
            $tipoNotificacao = "responsavel_acompanhando";
            $stmt = $conn->prepare("INSERT INTO protected_notifications (user_id, alert_id, notification_type, title, message) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE title = VALUES(title), message = VALUES(message), read_at = NULL");
            if (!$stmt) throw new Exception("Não foi possível preparar a notificação do protegido: " . $conn->error);
            $stmt->bind_param("iisss", $protegidoId, $idAlerta, $tipoNotificacao, $tituloNotificacao, $mensagemNotificacao);
            if (!$stmt->execute()) {
                $erro = $stmt->error;
                $stmt->close();
                throw new Exception("Não foi possível enviar a notificação ao protegido: " . $erro);
            }
            $stmt->close();

            out(["ok" => true, "id" => $idAlerta, "status" => "em_atendimento", "message" => "Acompanhamento registrado e protegido notificado."]);


        case "resolve_alert":

            needUser();

            $idAlerta = (int) ($d["id"] ?? 0);
            $responsavelId = uid();

            if ($idAlerta <= 0) {
                out([
                    "ok" => false,
                    "message" => "ID do alerta inválido."
                ], 400);
            }

            // Encerra apenas um alerta de uma pessoa vinculada
            // ao responsável e que já esteja em atendimento.
            $stmt = $conn->prepare("
        UPDATE alerts a
        INNER JOIN responsible_links rl
            ON rl.protected_user_id = a.user_id
        SET a.status = 'encerrado'
        WHERE a.id = ?
          AND rl.responsible_user_id = ?
          AND rl.status = 'active'
          AND LOWER(TRIM(a.status)) IN (
              'attended',
              'atendido',
              'atendida',
              'em_atendimento'
          )
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("ii", $idAlerta, $responsavelId);

            if (!$stmt->execute()) {
                $erro = $stmt->error;
                $stmt->close();
                throw new Exception("Erro ao encerrar atendimento: " . $erro);
            }

            $alteradas = $stmt->affected_rows;
            $stmt->close();

            // Se nenhuma linha foi alterada, verifica se o alerta
            // já estava encerrado e se pertence a uma pessoa vinculada.
            if ($alteradas < 1) {

                $check = $conn->prepare("
            SELECT LOWER(TRIM(a.status))
            FROM alerts a
            INNER JOIN responsible_links rl
                ON rl.protected_user_id = a.user_id
            WHERE a.id = ?
              AND rl.responsible_user_id = ?
              AND rl.status = 'active'
            LIMIT 1
        ");

                if (!$check) {
                    throw new Exception($conn->error);
                }

                $check->bind_param("ii", $idAlerta, $responsavelId);
                $check->execute();
                $check->bind_result($statusAtual);

                $encontrou = $check->fetch();
                $check->close();

                if (
                    !$encontrou ||
                    !in_array(
                        $statusAtual,
                        ['encerrado', 'encerrada', 'resolved', 'closed'],
                        true
                    )
                ) {
                    out([
                        "ok" => false,
                        "message" => "Não foi possível encerrar o alerta. Verifique se o atendimento foi confirmado."
                    ], 409);
                }
            }

            out([
                "ok" => true,
                "id" => $idAlerta,
                "status" => "encerrado",
                "message" => "Atendimento encerrado com sucesso."
            ]);

        /* =========================
           LOCALIZAÇÃO
        ========================= */
        case "location":

            needUser();

            $idUsuario = uid();
            $alertaId = (int) ($d["alerta_id"] ?? 0);
            $latitude = (float) ($d["latitude"] ?? 0);
            $longitude = (float) ($d["longitude"] ?? 0);

            // O SQL não possui uma tabela localizacoes.
            // Se houver um alerta informado, atualizamos a localização dele.
            if ($alertaId > 0) {
                $stmt = $conn->prepare("\n                    UPDATE alerts\n                    SET latitude = ?, longitude = ?\n                    WHERE id = ? AND user_id = ?\n                ");
                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                $stmt->bind_param(
                    "ddii",
                    $latitude,
                    $longitude,
                    $alertaId,
                    $idUsuario
                );
                $stmt->execute();
                $stmt->close();

                out(["ok" => true]);
            }

            out([
                "ok" => false,
                "message" => "O banco atual não possui uma tabela própria para localizações."
            ], 422);


        /* =========================
           PERFIL
        ========================= */
        case "save_profile":

            needUser();

            $id = uid();
            $nome = trim($d["nome"] ?? "");
            $email = strtolower(trim($d["email"] ?? ""));
            $telefone = trim($d["telefone"] ?? "");

            if (!$nome || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                out([
                    "ok" => false,
                    "message" => "Nome ou e-mail inválido."
                ], 422);
            }

            $stmt = $conn->prepare("\n                UPDATE users\n                SET name = ?, email = ?, phone = ?\n                WHERE id = ?\n            ");
            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("sssi", $nome, $email, $telefone, $id);
            $stmt->execute();
            $stmt->close();

            $_SESSION["nome"] = $nome;

            out(["ok" => true]);


        /* =========================
           PREFERÊNCIAS DO PROTEGIDO
        ========================= */
        case "settings":
            needUser();
            $id = uid();
            $conn->query("CREATE TABLE IF NOT EXISTS user_settings (
                user_id INT NOT NULL PRIMARY KEY,
                localizacao TINYINT(1) NOT NULL DEFAULT 1,
                modoDiscreto TINYINT(1) NOT NULL DEFAULT 0,
                alertas TINYINT(1) NOT NULL DEFAULT 1,
                notificacoes TINYINT(1) NOT NULL DEFAULT 1,
                sons TINYINT(1) NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $conn->query("INSERT IGNORE INTO user_settings (user_id) VALUES (" . (int)$id . ")");
            if (($_GET["mode"] ?? "get") === "save") {
                $allowed = ["localizacao", "modoDiscreto", "alertas", "notificacoes", "sons"];
                $key = (string)($d["key"] ?? "");
                if (!in_array($key, $allowed, true)) out(["ok"=>false,"message"=>"Configuração inválida."], 422);
                $value = !empty($d["value"]) ? 1 : 0;
                $stmt = $conn->prepare("UPDATE user_settings SET `$key` = ? WHERE user_id = ?");
                if (!$stmt) throw new Exception($conn->error);
                $stmt->bind_param("ii", $value, $id); $stmt->execute(); $stmt->close();
                out(["ok"=>true,"key"=>$key,"value"=>$value]);
            }
            $stmt = $conn->prepare("SELECT localizacao, modoDiscreto, alertas, notificacoes, sons FROM user_settings WHERE user_id = ? LIMIT 1");
            $stmt->bind_param("i", $id); $stmt->execute();
            $stmt->bind_result($loc,$discreto,$alertas,$notificacoes,$sons); $stmt->fetch(); $stmt->close();
            out(["ok"=>true,"settings"=>["localizacao"=>(bool)$loc,"modoDiscreto"=>(bool)$discreto,"alertas"=>(bool)$alertas,"notificacoes"=>(bool)$notificacoes,"sons"=>(bool)$sons]]);

        /* =========================
           NOTIFICAÇÕES DO PROTEGIDO
        ========================= */
        case "protected_notifications":
            needUser();
            $id = uid();
            $conn->query("CREATE TABLE IF NOT EXISTS user_notification_reads (
                user_id INT NOT NULL, alert_id INT NOT NULL, read_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, alert_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $conn->query("CREATE TABLE IF NOT EXISTS protected_notifications (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                alert_id INT NOT NULL,
                notification_type VARCHAR(40) NOT NULL,
                title VARCHAR(180) NOT NULL,
                message VARCHAR(500) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                read_at DATETIME NULL,
                UNIQUE KEY uq_protected_alert_notification (user_id, alert_id, notification_type),
                KEY idx_protected_notifications_unread (user_id, read_at, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            if (($_GET["mode"] ?? "get") === "read") {
                $stmt = $conn->prepare("INSERT IGNORE INTO user_notification_reads (user_id, alert_id) SELECT ?, id FROM alerts WHERE user_id = ?");
                $stmt->bind_param("ii", $id, $id); $stmt->execute(); $stmt->close();
                $stmt = $conn->prepare("UPDATE protected_notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL");
                $stmt->bind_param("i", $id); $stmt->execute(); $stmt->close();
                $stmt = $conn->prepare("UPDATE messages SET is_read=1, read_at=NOW() WHERE receiver_id=? AND is_read=0");
                $stmt->bind_param("i", $id); $stmt->execute(); $stmt->close();
                out(["ok"=>true]);
            }

            $stmt = $conn->prepare("SELECT a.id, a.type, a.message, a.status, a.created_at FROM alerts a LEFT JOIN user_notification_reads r ON r.alert_id=a.id AND r.user_id=? WHERE a.user_id=? AND r.alert_id IS NULL ORDER BY a.created_at DESC, a.id DESC LIMIT 20");
            $stmt->bind_param("ii", $id, $id); $stmt->execute();
            $stmt->bind_result($aid,$atype,$amsg,$astatus,$acreated); $items=[];
            while ($stmt->fetch()) $items[]=["id"=>(int)$aid,"tipo"=>$atype,"titulo"=>$amsg,"mensagem"=>$amsg,"status"=>$astatus,"created_at"=>$acreated];
            $stmt->close();

            $stmt = $conn->prepare("SELECT id, notification_type, title, message, created_at FROM protected_notifications WHERE user_id=? AND read_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 20");
            $stmt->bind_param("i", $id); $stmt->execute();
            $stmt->bind_result($nid,$ntype,$ntitle,$nmessage,$ncreated);
            while ($stmt->fetch()) $items[]=["id"=>"resp-".(int)$nid,"tipo"=>$ntype,"titulo"=>$ntitle,"mensagem"=>$nmessage,"status"=>$nmessage,"created_at"=>$ncreated];
            $stmt->close();

            $stmt = $conn->prepare("SELECT m.id, m.message, m.created_at, u.name FROM messages m INNER JOIN users u ON u.id=m.sender_id WHERE m.receiver_id=? AND m.is_read=0 ORDER BY m.created_at DESC LIMIT 20");
            $stmt->bind_param("i", $id); $stmt->execute();
            $stmt->bind_result($mid,$mtext,$mcreated,$mname);
            while ($stmt->fetch()) $items[]=["id"=>"msg-".(int)$mid,"tipo"=>"chat","titulo"=>"Nova mensagem de ".$mname,"mensagem"=>$mtext,"status"=>mb_substr($mtext,0,100,"UTF-8"),"created_at"=>$mcreated];
            $stmt->close();
            usort($items, function($a,$b) { return strcmp((string)$b["created_at"], (string)$a["created_at"]); });
            $items = array_slice($items, 0, 20);
            out(["ok"=>true,"items"=>$items,"unread_count"=>count($items)]);

        /* =========================
          CHAT
       ========================= */
        case "chat":

            needUser();

            $usuarioId = uid();
            $modo = $_GET["mode"] ?? "get";


            /*
             * =====================================================
             * LOCALIZAR O USUÁRIO VINCULADO
             * =====================================================
             */

            $stmt = $conn->prepare("
        SELECT
            CASE
                WHEN protected_user_id = ?
                    THEN responsible_user_id
                ELSE protected_user_id
            END AS contato_id
        FROM responsible_links
        WHERE
            status = 'active'
            AND (
                protected_user_id = ?
                OR responsible_user_id = ?
            )
        LIMIT 1
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param(
                "iii",
                $usuarioId,
                $usuarioId,
                $usuarioId
            );

            $stmt->execute();
            $stmt->bind_result($contatoId);

            if (!$stmt->fetch()) {

                $stmt->close();

                out([
                    "ok" => false,
                    "message" => "Você não possui um usuário vinculado."
                ], 403);
            }

            $stmt->close();

            $contatoId = (int) $contatoId;


            /*
             * =====================================================
             * BUSCAR DADOS DO CONTATO
             * =====================================================
             */

            $stmt = $conn->prepare("
        SELECT
            id,
            name,
            type
        FROM users
        WHERE id = ?
        LIMIT 1
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("i", $contatoId);
            $stmt->execute();

            $stmt->bind_result(
                $contatoIdBanco,
                $contatoNome,
                $contatoTipo
            );

            if (!$stmt->fetch()) {

                $stmt->close();

                out([
                    "ok" => false,
                    "message" => "Usuário vinculado não encontrado."
                ], 404);
            }

            $stmt->close();


            /*
             * =====================================================
             * ENVIAR MENSAGEM
             * =====================================================
             */

            if ($modo === "send") {

                $mensagem = trim($d["message"] ?? "");

                if ($mensagem === "") {

                    out([
                        "ok" => false,
                        "message" => "Digite uma mensagem."
                    ], 422);
                }

                if (mb_strlen($mensagem) > 500) {

                    out([
                        "ok" => false,
                        "message" => "A mensagem deve ter no máximo 500 caracteres."
                    ], 422);
                }


                /*
                 * Confirma que o vínculo continua ativo
                 */

                $stmt = $conn->prepare("
            SELECT id
            FROM responsible_links
            WHERE
                status = 'active'
                AND (
                    (
                        protected_user_id = ?
                        AND responsible_user_id = ?
                    )
                    OR
                    (
                        protected_user_id = ?
                        AND responsible_user_id = ?
                    )
                )
            LIMIT 1
        ");

                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                $stmt->bind_param(
                    "iiii",
                    $usuarioId,
                    $contatoId,
                    $contatoId,
                    $usuarioId
                );

                $stmt->execute();
                $stmt->bind_result($vinculoId);

                if (!$stmt->fetch()) {

                    $stmt->close();

                    out([
                        "ok" => false,
                        "message" => "Esse usuário não está mais vinculado a você."
                    ], 403);
                }

                $stmt->close();


                /*
                 * Salvar mensagem
                 */

                $stmt = $conn->prepare("
            INSERT INTO messages
            (
                sender_id,
                receiver_id,
                message
            )
            VALUES (?, ?, ?)
        ");

                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                $stmt->bind_param(
                    "iis",
                    $usuarioId,
                    $contatoId,
                    $mensagem
                );

                if (!$stmt->execute()) {

                    $erro = $stmt->error;
                    $stmt->close();

                    throw new Exception(
                        "Erro ao salvar mensagem: " . $erro
                    );
                }

                $mensagemId = $conn->insert_id;

                $stmt->close();

                out([
                    "ok" => true,
                    "message_id" => (int) $mensagemId
                ]);
            }


            /*
             * =====================================================
             * MARCAR MENSAGENS COMO LIDAS
             * =====================================================
             */

            if ($modo === "read") {

                $stmt = $conn->prepare("
            UPDATE messages
            SET
                is_read = 1,
                read_at = NOW()
            WHERE
                sender_id = ?
                AND receiver_id = ?
                AND is_read = 0
        ");

                if (!$stmt) {
                    throw new Exception($conn->error);
                }

                $stmt->bind_param(
                    "ii",
                    $contatoId,
                    $usuarioId
                );

                $stmt->execute();
                $stmt->close();

                out([
                    "ok" => true
                ]);
            }


            /*
             * =====================================================
             * CARREGAR HISTÓRICO
             * =====================================================
             */

            $stmt = $conn->prepare("
        SELECT
            m.id,
            m.sender_id,
            m.receiver_id,
            m.message,
            m.is_read,
            m.created_at,
            u.name AS sender_name
        FROM messages m
        INNER JOIN users u
            ON u.id = m.sender_id
        WHERE
            (
                m.sender_id = ?
                AND m.receiver_id = ?
            )
            OR
            (
                m.sender_id = ?
                AND m.receiver_id = ?
            )
        ORDER BY m.created_at ASC
        LIMIT 100
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param(
                "iiii",
                $usuarioId,
                $contatoId,
                $contatoId,
                $usuarioId
            );

            $stmt->execute();

            $stmt->bind_result(
                $mensagemId,
                $senderId,
                $receiverId,
                $texto,
                $lida,
                $criadoEm,
                $senderName
            );

            $mensagens = [];

            while ($stmt->fetch()) {

                $mensagens[] = [
                    "id" => (int) $mensagemId,
                    "sender_id" => (int) $senderId,
                    "receiver_id" => (int) $receiverId,
                    "message" => $texto,
                    "is_read" => (int) $lida,
                    "created_at" => $criadoEm,
                    "sender_name" => $senderName
                ];
            }

            $stmt->close();

            $stmtUnread = $conn->prepare("SELECT COUNT(*) FROM messages WHERE sender_id = ? AND receiver_id = ? AND is_read = 0");
            $stmtUnread->bind_param("ii", $contatoId, $usuarioId);
            $stmtUnread->execute(); $stmtUnread->bind_result($mensagensNaoLidas); $stmtUnread->fetch(); $stmtUnread->close();

            /* Marca como lida somente quando o chat está efetivamente aberto. */
            if (($_GET["mark_read"] ?? "0") === "1") {
            $stmt = $conn->prepare("
        UPDATE messages
        SET
            is_read = 1,
            read_at = NOW()
        WHERE
            sender_id = ?
            AND receiver_id = ?
            AND is_read = 0
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param(
                "ii",
                $contatoId,
                $usuarioId
            );

            $stmt->execute();
            $stmt->close();
            }

            /*
             * =====================================================
             * RESPOSTA
             * =====================================================
             */

            out([
                "ok" => true,
                "unread_count" => (int)$mensagensNaoLidas,
                "usuario_id" => $usuarioId,

                "contato" => [
                    "id" => (int) $contatoIdBanco,
                    "nome" => $contatoNome,
                    "tipo" => $contatoTipo
                ],

                "messages" => $mensagens
            ]);

        /* =========================
           CONVITE
        ========================= */
        case "generate_invite":

            needUser();

            $id = uid();
            $codigo = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));

            $stmt = $conn->prepare("\n                UPDATE users\n                SET invite_code = ?\n                WHERE id = ?\n            ");
            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("si", $codigo, $id);
            $stmt->execute();
            $stmt->close();

            out([
                "ok" => true,
                "codigo" => $codigo
            ]);


        /* =========================
           ESTATÍSTICAS ADMIN
        ========================= */
        case "admin_stats":

            needAdmin();

            $stats = [];

            $stmt = $conn->prepare("SELECT COUNT(*) FROM users WHERE type <> 'admin'");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->execute();
            $stmt->bind_result($total);
            $stmt->fetch();
            $stmt->close();
            $stats["usuarios"] = (int) $total;

            $stmt = $conn->prepare("SELECT COUNT(*) FROM devices");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->execute();
            $stmt->bind_result($total);
            $stmt->fetch();
            $stmt->close();
            $stats["dispositivos"] = (int) $total;

            $stmt = $conn->prepare("SELECT COUNT(*) FROM alerts");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->execute();
            $stmt->bind_result($total);
            $stmt->fetch();
            $stmt->close();
            $stats["alertas"] = (int) $total;

            $stmt = $conn->prepare("SELECT COUNT(*) FROM alerts WHERE status = 'open'");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->execute();
            $stmt->bind_result($total);
            $stmt->fetch();
            $stmt->close();
            $stats["ativos"] = (int) $total;

            $stmt = $conn->prepare("SELECT COUNT(*) FROM alerts WHERE status = 'resolved'");
            if (!$stmt)
                throw new Exception($conn->error);
            $stmt->execute();
            $stmt->bind_result($total);
            $stmt->fetch();
            $stmt->close();
            $stats["resolvidos"] = (int) $total;

            out([
                "ok" => true,
                "stats" => $stats
            ]);


        /* =========================
           ADMIN - USUÁRIOS
        ========================= */
        case "admin_users":

            needAdmin();

            $stmt = $conn->prepare("\n                SELECT id, name, email, phone, type, status, created_at\n                FROM users\n                WHERE type <> 'admin'\n                ORDER BY id DESC\n            ");
            if (!$stmt)
                throw new Exception($conn->error);

            $stmt->execute();
            $stmt->bind_result($id, $nome, $email, $telefone, $tipo, $status, $criado);

            $items = [];
            while ($stmt->fetch()) {
                $items[] = [
                    "id" => (int) $id,
                    "nome" => $nome,
                    "email" => $email,
                    "telefone" => $telefone,
                    "tipo" => $tipo,
                    "ativo" => $status === "admin" ? 1 : 0,
                    "criado_em" => $criado
                ];
            }
            $stmt->close();

            out([
                "ok" => true,
                "items" => $items
            ]);


        /* =========================
           ADMIN - ALERTAS
        ========================= */
        case "admin_alerts":

            needAdmin();

            $stmt = $conn->prepare("\n                SELECT\n                    a.id,\n                    a.type,\n                    a.message,\n                    a.status,\n                    a.latitude,\n                    a.longitude,\n                    a.created_at,\n                    u.name AS usuario\n                FROM alerts a\n                LEFT JOIN users u ON u.id = a.user_id\n                ORDER BY a.id DESC\n            ");
            if (!$stmt)
                throw new Exception($conn->error);

            $stmt->execute();
            $stmt->bind_result($id, $tipo, $mensagem, $status, $latitude, $longitude, $criado, $usuario);

            $items = [];
            while ($stmt->fetch()) {
                $items[] = [
                    "id" => (int) $id,
                    "tipo" => $tipo,
                    "titulo" => $mensagem,
                    "descricao" => $mensagem,
                    "status" => $status,
                    "latitude" => $latitude,
                    "longitude" => $longitude,
                    "data_inicio" => $criado,
                    "data_fim" => null,
                    "usuario" => $usuario
                ];
            }
            $stmt->close();

            out([
                "ok" => true,
                "items" => $items
            ]);


        /* =========================
           ADMIN - DISPOSITIVOS
        ========================= */
        case "admin_devices":

            needAdmin();

            $stmt = $conn->prepare("\n                SELECT d.id, d.user_id, d.name, d.device_code, d.status, d.last_seen, d.created_at,\n                       u.name AS usuario\n                FROM devices d\n                LEFT JOIN users u ON u.id = d.user_id\n                ORDER BY d.id DESC\n            ");
            if (!$stmt)
                throw new Exception($conn->error);

            $stmt->execute();
            $stmt->bind_result($id, $userId, $nome, $codigo, $status, $lastSeen, $criado, $usuario);

            $items = [];
            while ($stmt->fetch()) {
                $items[] = [
                    "id" => (int) $id,
                    "usuario_id" => (int) $userId,
                    "nome" => $nome,
                    "device_code" => $codigo,
                    "status" => $status,
                    "last_seen" => $lastSeen,
                    "criado_em" => $criado,
                    "usuario" => $usuario
                ];
            }
            $stmt->close();

            out([
                "ok" => true,
                "items" => $items
            ]);


        /* =========================
           ADMIN - CONTATOS
        ========================= */
        case "admin_contacts":

            needAdmin();

            $stmt = $conn->prepare("\n                SELECT c.id, c.user_id, c.name, c.phone, c.relationship, c.is_primary, c.created_at,\n                       u.name AS usuario\n                FROM emergency_contacts c\n                JOIN users u ON u.id = c.user_id\n                ORDER BY c.id DESC\n            ");
            if (!$stmt)
                throw new Exception($conn->error);

            $stmt->execute();
            $stmt->bind_result($id, $userId, $nome, $telefone, $relacao, $principal, $criado, $usuario);

            $items = [];
            while ($stmt->fetch()) {
                $items[] = [
                    "id" => (int) $id,
                    "usuario_id" => (int) $userId,
                    "nome" => $nome,
                    "telefone" => $telefone,
                    "relacao" => $relacao,
                    "principal" => (int) $principal,
                    "criado_em" => $criado,
                    "usuario" => $usuario
                ];
            }
            $stmt->close();

            out([
                "ok" => true,
                "items" => $items
            ]);


        /* =========================
           ADMIN - RELATÓRIO
        ========================= */
        case "admin_report":

            needAdmin();

            $stmt = $conn->prepare("\n                SELECT\n                    entry_date AS dia,\n                    mood AS tipo,\n                    COUNT(*) AS quantidade\n                FROM diary_entries\n                GROUP BY entry_date, mood\n                ORDER BY dia\n            ");
            if (!$stmt)
                throw new Exception($conn->error);

            $stmt->execute();
            $stmt->bind_result($dia, $tipo, $quantidade);

            $items = [];
            while ($stmt->fetch()) {
                $items[] = [
                    "dia" => $dia,
                    "tipo" => $tipo,
                    "quantidade" => (int) $quantidade
                ];
            }
            $stmt->close();

            out([
                "ok" => true,
                "items" => $items
            ]);

        case "alert_history":

            needUser();

            // O histórico da pessoa protegida consulta todos os alertas
            // vinculados à sessão atual, diretamente no banco.
            $usuarioId = uid();
            $stmt = $conn->prepare("
                SELECT id, type, message, status, latitude, longitude, created_at
                FROM alerts
                WHERE user_id = ?
                ORDER BY created_at DESC, id DESC
            ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("i", $usuarioId);
            $stmt->execute();
            $stmt->bind_result($idAlerta, $tipo, $mensagem, $status, $latitude, $longitude, $criadoEm);

            $alertas = [];
            while ($stmt->fetch()) {
                $localizacao = "Localização não informada";
                if ($latitude !== null && $longitude !== null) {
                    $localizacao = "Coordenadas: " . $latitude . ", " . $longitude;
                }

                $alertas[] = [
                    "id" => (int) $idAlerta,
                    "tipo" => $tipo,
                    "titulo" => $mensagem,
                    "mensagem" => $mensagem,
                    "status" => $status,
                    "latitude" => $latitude,
                    "longitude" => $longitude,
                    "localizacao" => $localizacao,
                    "contatos" => [],
                    "created_at" => $criadoEm
                ];
            }
            $stmt->close();

            out([
                "ok" => true,
                "alertas" => $alertas
            ]);


        case "responsible_alert_history":

            needUser();

            $responsavelId = uid();

            // Localiza a pessoa protegida vinculada
            $stmt = $conn->prepare("
        SELECT protected_user_id
        FROM responsible_links
        WHERE responsible_user_id = ?
          AND status = 'active'
        LIMIT 1
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("i", $responsavelId);
            $stmt->execute();
            $stmt->bind_result($protegidoId);

            if (!$stmt->fetch()) {
                $stmt->close();

                out([
                    "ok" => true,
                    "alertas" => [],
                    "total" => 0
                ]);
            }

            $stmt->close();

            // Contagem total real, independente do limite de cinco itens exibidos no histórico.
            $stmt = $conn->prepare("SELECT COUNT(*) FROM alerts WHERE user_id = ?");
            if (!$stmt) throw new Exception($conn->error);
            $stmt->bind_param("i", $protegidoId);
            $stmt->execute();
            $stmt->bind_result($totalAlertas);
            $stmt->fetch();
            $stmt->close();

            // Busca os 5 alertas mais recentes dessa pessoa
            $stmt = $conn->prepare("
        SELECT
            id,
            type,
            message,
            status,
            created_at
        FROM alerts
        WHERE user_id = ?
        ORDER BY created_at DESC, id DESC
        LIMIT 5
    ");

            if (!$stmt) {
                throw new Exception($conn->error);
            }

            $stmt->bind_param("i", $protegidoId);
            $stmt->execute();

            $stmt->bind_result(
                $alertaId,
                $tipo,
                $mensagem,
                $status,
                $criadoEm
            );

            $alertas = [];

            while ($stmt->fetch()) {
                $alertas[] = [
                    "id" => (int) $alertaId,
                    "tipo" => $tipo,
                    "mensagem" => $mensagem,
                    "status" => $status,
                    "created_at" => $criadoEm
                ];
            }

            $stmt->close();

            out([
                "ok" => true,
                "alertas" => $alertas,
                "total" => (int) $totalAlertas
            ]);

            break;


        default:

            out([
                "ok" => false,
                "message" => "Ação não encontrada."
            ], 404);
    }

} catch (Throwable $e) {
    out([
        "ok" => false,
        "message" => "Erro no servidor.",
        "detail" => $e->getMessage(),
        "line" => $e->getLine()
    ], 500);
}