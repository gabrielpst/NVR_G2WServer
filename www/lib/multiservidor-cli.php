<?php
/*
 * G2W Monitor — multiservidor, linha de comando (2026-12). Só no container:
 *
 *   php multiservidor-cli.php sincronizar [--laco=20]   lista de câmeras de cada secundário
 *   php multiservidor-cli.php listar                    servidores conectados (sem segredo)
 *   php multiservidor-cli.php cadastrar --nome=<nome> --url=https://<ip>:7001 [--id=<id>]
 *        a chave entre servidores vem pela ENTRADA PADRÃO (nunca na linha de
 *        comando, que aparece em ps e no histórico)
 *   php multiservidor-cli.php ativar <id> | desativar <id>
 *
 * Nunca escreve chave, pin nem token na saída.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('INDVR', true);
define('site_path', '/usr/share/bluecherry/www/');
define('lib_path', site_path.'lib/');
define('ctl_path', site_path.'ajax/');
define('template_path', site_path.'template/');
require_once site_path.'vendor/autoload.php';
require_once lib_path.'lib.php';

function sair($codigo, $msg) { fwrite($codigo ? STDERR : STDOUT, $msg."\n"); exit($codigo); }
function opcao($nome, $padrao = null)
{
    global $argv;
    foreach ($argv as $a) if (strpos($a, '--'.$nome.'=') === 0) return substr($a, strlen($nome) + 3);
    return $padrao;
}

$cmd = isset($argv[1]) ? $argv[1] : '';

if ($cmd === 'sincronizar') {
    if (G2WMulti::ehSecundario()) {
        // secundário não puxa nada; dorme para o laço do entrypoint não girar
        if (opcao('laco')) { while (true) sleep(3600); }
        sair(0, 'secundário: nada a sincronizar');
    }
    $laco = intval(opcao('laco', 0));
    do {
        $t0 = time();
        try {
            G2WMulti::sincronizar();
        } catch (Throwable $e) {
            fwrite(STDERR, date('c').' [multiservidor] '.$e->getMessage()."\n");
            // banco fora: a próxima consulta reconecta (database::check_connection)
        }
        if ($laco) sleep(max(5, $laco - (time() - $t0)));
    } while ($laco);
    exit(0);
}

if ($cmd === 'listar') {
    foreach (G2WMulti::servidores() as $s) {
        echo $s['id'], "\t", $s['nome'], "\t", $s['url'], "\t", $s['estado'], "\t", $s['cameras'], " câmeras\t",
            $s['ultimo_contato'] ? date('Y-m-d H:i:s', $s['ultimo_contato']) : '-', "\t", $s['ultimo_erro'], "\n";
    }
    exit(0);
}

if ($cmd === 'cadastrar') {
    $chave = trim((string)fgets(STDIN));
    try {
        $id = G2WMulti::cadastrar(opcao('nome', ''), opcao('url', ''), $chave, intval(opcao('id', 0)));
    } catch (InvalidArgumentException $e) {
        sair(2, 'Não cadastrado: '.$e->getMessage());
    }
    sair(0, 'Servidor cadastrado: id '.$id);
}

if ($cmd === 'ativar' || $cmd === 'desativar') {
    $id = isset($argv[2]) ? intval($argv[2]) : 0;
    if ($id < 1) sair(2, 'Informe o id do servidor.');
    G2WMulti::ativar($id, $cmd === 'ativar');
    sair(0, 'ok');
}

sair(2, 'Uso: sincronizar [--laco=N] | listar | cadastrar --nome= --url= (chave pela entrada) | ativar <id> | desativar <id>');
