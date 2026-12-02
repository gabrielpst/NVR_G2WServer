<?php

/**
 * G2W Monitor — rotas do SECUNDÁRIO para o principal (multiservidor, 2026-12).
 *
 *   GET /interservidor/cameras                          lista de câmeras e estado
 *   GET /interservidor/hls-token                        chave do ao vivo (/hls/...)
 *   GET /interservidor/eventos?camera=&inicio=&fim=     gravações (epoch s)
 *   GET /interservidor/midia?camera=&id=                arquivo gravado (com Range)
 *   GET /interservidor/miniatura?camera=                foto recente da câmera
 *   GET /interservidor/trecho?camera=&inicio=&fim=      trecho num MP4 (como /media/trecho)
 *
 * Só existe com /etc/g2w/multiservidor.json em modo "secundario" (senão 404)
 * e só atende quem manda X-G2W-Servidor-Chave igual à do arquivo
 * /etc/g2w/servidor.chave (guardada como sha256; a chave não fica aqui).
 * Não usa login nem sessão. Nunca devolve endereço nem credencial de câmera.
 * Quem pode ver o quê é decidido no principal: aqui a chave vale para todas as
 * câmeras deste servidor, por isso ele não pode ser publicado na internet.
 */
class interservidor extends Controller
{
    const LIMITE_EVENTOS = 20000;
    const JANELA_EVENTOS = 8 * 86400;

    public function __construct()
    {
        parent::__construct();
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        header_remove('Set-Cookie');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header(G2WMulti::CAB_PROTOCOLO.': '.G2WMulti::PROTOCOLO.'; '.G2WMulti::VERSAO);

        if (!G2WMulti::ehSecundario()) $this->responder(404, array('erro' => 'nao_encontrado'));
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') $this->responder(405, array('erro' => 'so_leitura'));

        $esperado = self::hashConfigurado();
        if ($esperado === null) $this->responder(403, array('erro' => 'chave_nao_configurada'));
        $recebido = isset($_SERVER['HTTP_X_G2W_SERVIDOR_CHAVE']) ? (string)$_SERVER['HTTP_X_G2W_SERVIDOR_CHAVE'] : '';
        if (!hash_equals($esperado, hash('sha256', $recebido))) {
            error_log('g2w-interservidor chave recusada de '.($_SERVER['REMOTE_ADDR'] ?? '?'));
            $this->responder(401, array('erro' => 'chave_invalida'));
        }
    }

    /* "sha256:<64 hex>" no arquivo. */
    private static function hashConfigurado()
    {
        $t = @file_get_contents(G2WMulti::ARQ_CHAVE);
        if ($t === false) return null;
        $t = strtolower(trim($t));
        return preg_match('/^sha256:([0-9a-f]{64})$/', $t, $m) ? $m[1] : null;
    }

    private function responder($codigo, $corpo)
    {
        http_response_code($codigo);
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode($corpo, JSON_UNESCAPED_UNICODE));
    }

    private function inteiro($nome, $min = 1)
    {
        $v = isset($_GET[$nome]) && is_string($_GET[$nome]) ? $_GET[$nome] : '';
        if ($v === '' || strlen($v) > 10 || !ctype_digit($v) || intval($v) < $min) $this->responder(422, array('erro' => 'parametro_'.$nome));
        return intval($v);
    }

    private function cameraExiste($id)
    {
        $r = G2WGestao::q("SELECT id, device_name, disabled FROM Devices WHERE id=?", 'i', array($id));
        if (!$r || in_array($id, G2WGestao::idsRemovidas(), true)) $this->responder(404, array('erro' => 'camera_nao_encontrada'));
        return $r[0];
    }

    private static function admin()
    {
        $r = G2WGestao::q("SELECT id FROM Users WHERE access_setup=1 ORDER BY id LIMIT 1");
        return $r ? intval($r[0]['id']) : 0;
    }

    public function getData() { $this->responder(404, array('erro' => 'nao_encontrado')); }

    public function getCameras()
    {
        $formatos = G2WGestao::formatos();
        $res = array();
        foreach (G2WGestao::cameras() as $c) {
            $id = intval($c['id']);
            $res[] = array(
                'id' => $id, 'nome' => (string)$c['nome'], 'desativada' => (bool)$c['desativada'],
                'estado' => $c['estado']['nivel'], 'rotulo' => $c['estado']['rotulo'], 'no_ar' => (bool)$c['no_ar'],
                'antiga' => null, 'formato' => isset($formatos[$id]) ? $formatos[$id] : 'auto',
                // para o painel do principal (cartão da câmera)
                'detalhe' => (string)$c['estado']['detalhe'], 'ultima' => $c['ultima_gravacao'],
                'gravando' => (bool)$c['gravando'], 'imagem_ts' => $c['imagem_ts'],
                'retencao_dias' => $c['retencao_dias'], 'bytes' => $c['bytes'], 'mais_antiga' => $c['mais_antiga'],
            );
        }
        // gravação mais antiga ainda no disco (a mesma regra do devices.php)
        $antigas = array();
        foreach (G2WGestao::q("SELECT device_id, MIN(start) AS a FROM Media WHERE archive=0 AND filepath<>'' GROUP BY device_id") as $a) {
            $antigas[intval($a['device_id'])] = intval($a['a']);
        }
        foreach ($res as $k => $c) if (isset($antigas[$c['id']])) $res[$k]['antiga'] = $antigas[$c['id']];
        $this->responder(200, array(
            'servidor' => array('ok' => (G2WGestao::sinalMotor() !== null), 'agora' => time(),
                'versao' => G2WMulti::VERSAO, 'protocolo' => G2WMulti::PROTOCOLO),
            'cameras' => $res,
        ));
    }

    /* Uma chave do ao vivo do administrador deste servidor (o principal usa em
     * /hls/<câmera>/0/...). O motor a renova enquanto é usada; parada, some
     * em 5 min (limpeza do mediaHls). */
    public function getHlsToken()
    {
        $admin = self::admin();
        if (!$admin) $this->responder(500, array('erro' => 'sem_administrador'));
        $token = bin2hex(random_bytes(20));
        G2WGestao::q("INSERT INTO HlsAuthTokens (user_id, token, date) VALUES (?, ?, now())", 'is', array($admin, $token));
        G2WGestao::q("DELETE FROM HlsAuthTokens WHERE date < now() - INTERVAL 5 MINUTE");
        $this->responder(200, array('token' => $token));
    }

    public function getEventos()
    {
        $cam = $this->inteiro('camera');
        $inicio = $this->inteiro('inicio', 0);
        $fim = $this->inteiro('fim', 0);
        if ($fim < $inicio || $fim - $inicio > self::JANELA_EVENTOS) $this->responder(422, array('erro' => 'janela'));
        $this->cameraExiste($cam);
        $linhas = G2WGestao::q("SELECT e.id, e.time, e.length, e.level_id, e.type_id, e.media_id, m.size AS media_size,
                ((m.size>0 OR m.end=0) AND m.filepath!='' AND m.archive=0) AS media_available,
                IFNULL(TIMESTAMPDIFF(SECOND, m.start, m.end), 0) AS media_duration
            FROM EventsCam e LEFT JOIN Media m ON e.media_id=m.id
            WHERE e.device_id=? AND e.archive=0 AND (e.media_id IS NULL OR (m.archive=0 AND m.filepath!=''))
                AND e.time>=? AND e.time<=?
            ORDER BY e.id DESC LIMIT ".self::LIMITE_EVENTOS, 'iii', array($cam, $inicio, $fim));
        $res = array();
        foreach ($linhas as $l) {
            $res[] = array(
                'id' => intval($l['id']), 'time' => intval($l['time']), 'length' => intval($l['length']),
                'level_id' => (string)$l['level_id'], 'type_id' => (string)$l['type_id'],
                'media_id' => $l['media_id'] === null ? null : intval($l['media_id']),
                'media_size' => $l['media_size'] === null ? null : intval($l['media_size']),
                'media_available' => (bool)intval($l['media_available']),
                'media_duration' => intval($l['media_duration']),
            );
        }
        $this->responder(200, array('eventos' => $res));
    }

    /* Gravações de um dia da câmera (linha do tempo do painel), no fuso
     * deste servidor. Ids de gravação daqui; o principal os traduz. */
    public function getDia()
    {
        $cam = $this->inteiro('camera');
        $dia = isset($_GET['dia']) && is_string($_GET['dia']) ? $_GET['dia'] : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) $this->responder(422, array('erro' => 'parametro_dia'));
        $this->cameraExiste($cam);
        G2WGestao::aplicarFuso();
        try {
            $r = G2WGestao::gravacoesDoDia($cam, $dia);
        } catch (InvalidArgumentException $e) {
            $this->responder(422, array('erro' => 'parametro_dia'));
        }
        $pri = G2WGestao::q("SELECT MIN(start) AS t FROM Media WHERE device_id=? AND filepath<>'' AND archive=0", 'i', array($cam));
        $r['primeiro_dia'] = !empty($pri[0]['t']) ? date('Y-m-d', intval($pri[0]['t'])) : null;
        $r['agora'] = time();
        $r['hoje'] = date('Y-m-d');
        $this->responder(200, $r);
    }

    public function getMidia()
    {
        $cam = $this->inteiro('camera');
        $id = $this->inteiro('id');
        $r = G2WGestao::q("SELECT device_id, filepath, archive FROM Media WHERE id=?", 'i', array($id));
        // a gravação precisa ser da câmera pedida: o principal conferiu a
        // permissão pela câmera, não pela gravação
        if (!$r || intval($r[0]['device_id']) !== $cam || intval($r[0]['archive']) || !is_file((string)$r[0]['filepath'])) {
            $this->responder(404, array('erro' => 'gravacao_nao_encontrada'));
        }
        require_once ctl_path.'media/mediaRequest.php';
        header_remove('Content-Type');
        dl_file_resumable($r[0]['filepath']);
    }

    public function getMiniatura()
    {
        $cam = $this->inteiro('camera');
        $c = $this->cameraExiste($cam);
        require_once '/usr/share/bluecherry/snapshots/snapshot-lib.php';
        $snap = bc_snap_path($cam);
        if (!file_exists($snap)) {
            $d = data::getObject('Devices', 'id', $cam);
            if (!empty($d[0]) && !intval($d[0]['disabled'])) bc_snap_grab(bc_snap_rtsp_url($d[0]), $snap, 15, bc_snap_filtro(G2WGestao::formatoDe($cam)));
        }
        if (!file_exists($snap)) $this->responder(404, array('erro' => 'sem_miniatura'));
        header('Content-Type: image/jpeg');
        header('X-G2W-Miniatura-Hora: '.intval(@filemtime($snap)));
        readfile($snap);
        exit;
    }

    public function getTrecho()
    {
        $cam = $this->inteiro('camera');
        $this->cameraExiste($cam);
        $admin = self::admin();
        if (!$admin) $this->responder(500, array('erro' => 'sem_administrador'));
        require_once ctl_path.'media/mediaTrecho.php';
        require_once lib_path.'InterservidorTrecho.php';
        $_GET['id'] = (string)$cam;
        $t = new interservidorTrecho($admin);
        $t->getData();
    }
}
