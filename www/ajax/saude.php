<?php

/**
 * Saúde das câmeras para o monitoramento externo (Zabbix).
 *
 *   GET /ajax/saude.php     cabeçalho X-Saude-Token: <token>
 *
 * Não usa login nem sessão. O token fica num arquivo fora do repositório e da
 * imagem (ARQ_TOKEN, montado por volume em cada servidor); sem esse arquivo o
 * endpoint fica desligado e responde 403. A resposta traz só o estado: nenhum
 * endereço, credencial ou dado de usuário.
 *
 *   {"servidor":{"ok":true,"agora":<epoch>},
 *    "cameras":[{"id":54,"nome":"...","estado":"erro","rotulo":"Fora do ar",
 *                "no_ar":false,"seg_sem_sinal":312}]}
 *
 * servidor.ok  o motor (bc-server) está publicando o sinal das câmeras
 * no_ar        a câmera está entregando vídeo agora; é o campo para alerta
 * seg_sem_sinal  0 quando no ar; segundos sem pacote quando fora; null
 *                quando não dá para saber (motor parado)
 *
 * Câmera desativada no sistema não entra na lista.
 */
class saude extends Controller {

    const ARQ_TOKEN = '/etc/g2w/saude.token';
    const TOKEN_MIN = 32;

    private function responder($codigo, $corpo)
    {
        http_response_code($codigo);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        die(json_encode($corpo, JSON_UNESCAPED_UNICODE));
    }

    private static function tokenConfigurado()
    {
        $t = @file_get_contents(self::ARQ_TOKEN);
        if ($t === false) return null;
        $t = trim($t);
        return (strlen($t) >= self::TOKEN_MIN) ? $t : null;
    }

    public function getData()
    {
        // lib.php abre uma sessão para todo pedido; este endpoint não usa.
        // Sem isto, cada consulta do monitoramento deixaria um arquivo de
        // sessão e devolveria um cookie.
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        header_remove('Set-Cookie');

        $esperado = self::tokenConfigurado();
        if ($esperado === null) $this->responder(403, array('erro' => 'saude_desligada'));

        $recebido = isset($_SERVER['HTTP_X_SAUDE_TOKEN']) ? (string)$_SERVER['HTTP_X_SAUDE_TOKEN'] : '';
        // tempo constante, sem revelar nem o tamanho do token
        if (!hash_equals(hash('sha256', $esperado), hash('sha256', $recebido))) {
            $this->responder(401, array('erro' => 'token_invalido'));
        }

        $cameras = array();
        foreach (G2WGestao::cameras() as $c) {
            // desativada de propósito não é câmera a vigiar: fica fora da lista
            if ($c['desativada']) continue;
            $cameras[] = array(
                'id' => intval($c['id']),
                'nome' => (string)$c['nome'],
                'estado' => $c['estado']['nivel'],
                'rotulo' => $c['estado']['rotulo'],
                'no_ar' => (bool)$c['no_ar'],
                'seg_sem_sinal' => ($c['seg_sem_sinal'] === null) ? null : intval($c['seg_sem_sinal']),
            );
        }

        // G2W 2026-12, multiservidor: estado de cada secundário conectado
        // (ok, fora, chave, nunca, desativado), para um aviso por servidor
        $servidores = array();
        foreach (G2WMulti::servidores() as $sv) {
            $servidores[] = array('id' => $sv['id'], 'nome' => $sv['nome'], 'estado' => $sv['estado'],
                'ok' => ($sv['estado'] === 'ok'), 'cameras' => $sv['cameras'],
                'seg_sem_resposta' => $sv['ultimo_contato'] ? max(0, time() - $sv['ultimo_contato']) : null);
        }

        $this->responder(200, array(
            'servidor' => array('ok' => (G2WGestao::sinalMotor() !== null), 'agora' => time()),
            'cameras' => $cameras,
            'servidores' => $servidores,
        ));
    }

    public function postData()
    {
        $this->responder(405, array('erro' => 'metodo_nao_permitido'));
    }
}
