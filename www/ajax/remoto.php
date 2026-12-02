<?php

/**
 * G2W Monitor — ao vivo de câmera de outro servidor, no PRINCIPAL
 * (multiservidor, 2026-12).
 *
 *   GET /remoto/hls/<câmera>/0/playlist.m3u8?authtoken=<chave>
 *   GET /remoto/hls/<câmera>/0/<n>/payload.ts?authtoken=<chave>
 *
 * O /media/hls devolve este endereço para câmera remota (id >=
 * G2WMulti::ID_REMOTA_MIN); o app só troca a base, como já faz com /hls/.
 * A chave é a mesma do ao vivo local (HlsAuthTokens, uma por sessão, apagada
 * quando outro aparelho assume). Sem chave, vale cookie ou Basic.
 * Permissão conferida aqui, a cada pedido, com a regra do principal. O
 * secundário recebe o pedido com a chave dele (do Admin de lá), que nunca
 * chega ao app.
 */
class remoto extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    private function negar($codigo, $msg)
    {
        http_response_code($codigo);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        die($msg);
    }

    public function getData() { $this->negar(404, 'Rota não encontrada.'); }

    public function getHls()
    {
        $caminho = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!preg_match('#^/remoto/hls/(\d{6})/0/(playlist\.m3u8|(\d{1,12})/payload\.ts)$#', (string)$caminho, $m)) {
            $this->negar(404, 'Rota não encontrada.');
        }
        $camId = intval($m[1]);
        $segmento = isset($m[3]) && $m[3] !== '' ? $m[3] : null;
        if (!G2WMulti::ehRemota($camId)) $this->negar(404, 'Câmera não encontrada.');

        // quem pede: pela chave do ao vivo, ou pela sessão/Basic
        $token = isset($_GET['authtoken']) && is_string($_GET['authtoken']) ? $_GET['authtoken'] : '';
        if ($token !== '') {
            if (!preg_match('/^[0-9a-f]{40}$/', $token)) $this->negar(403, 'Chave inválida.');
            $r = G2WGestao::q("SELECT user_id FROM HlsAuthTokens WHERE token=? LIMIT 1", 's', array($token));
            if (!$r) $this->negar(403, 'Chave inválida ou vencida.');
            $user = new user('id', intval($r[0]['user_id']));
            if (empty($user->info['id'])) $this->negar(403, 'Chave inválida.');
            // a chave não usa a sessão: não deixar arquivo nem cookie por pedido
            if (empty($_SESSION['id'])) { session_destroy(); header_remove('Set-Cookie'); }
            else session_write_close();
        } else {
            $this->chAccess('basic');
            $user = $this->user;
            session_write_close();
        }
        $u = $user->info;
        if (!intval($u['access_setup']) && !intval($u['access_web']) && !intval($u['access_remote'])) $this->negar(403, 'Usuário desativado.');
        if (!$user->camPermission($camId)) $this->negar(403, 'Câmera não liberada para o seu usuário.');

        $cam = G2WMulti::camera($camId);
        if (!$cam) $this->negar(404, 'Câmera não encontrada.');
        if ($cam['desativada']) $this->negar(404, 'Câmera desativada.');
        if ($cam['servidor_fora']) $this->negar(503, 'Servidor da câmera fora do ar.');
        $srv = G2WMulti::servidorDaCamera($cam);
        if (!$srv) $this->negar(503, 'Servidor da câmera fora do ar.');

        $rid = intval($cam['remoto_id']);
        $rota = '/hls/'.$rid.'/0/'.($segmento === null ? 'playlist.m3u8' : $segmento.'/payload.ts');

        if ($segmento === null) {
            // a chave local só é renovada pelo motor quando ele a vê; aqui
            // quem a vê somos nós
            if ($token !== '') G2WGestao::q("UPDATE HlsAuthTokens SET date=now() WHERE token=?", 's', array($token));
            $r = $this->pedirHls($srv, $rota, 8);
            if ($r['codigo'] !== 200) $this->negar($r['codigo'] === 404 ? 404 : 502, 'O servidor da câmera não entregou o vídeo.');
            header('Content-Type: application/vnd.apple.mpegurl');
            header('Cache-Control: no-cache, no-store');
            die($this->reescrever($r['corpo'], $token));
        }

        // segmento: em fluxo, sem guardar
        $tok = G2WMulti::tokenHls($srv);
        if (!$tok) $this->negar(502, 'O servidor da câmera não entregou o vídeo.');
        $ok = G2WMulti::repassar($srv, $rota, array('authtoken' => $tok),
            array('Content-Type', 'Content-Length', 'Cache-Control'), 30);
        if (!$ok) $this->negar(502, 'O servidor da câmera não entregou o vídeo.');
        exit;
    }

    /* Playlist do secundário, com a chave dele; uma renovação se recusada. */
    private function pedirHls($srv, $rota, $tempo)
    {
        $r = array('codigo' => 0, 'corpo' => '');
        for ($tentativa = 0; $tentativa < 2; $tentativa++) {
            $tok = G2WMulti::tokenHls($srv, $tentativa > 0);
            if (!$tok) break;
            $r = G2WMulti::pedirCru($srv, $rota, array('authtoken' => $tok), array('tempo' => $tempo));
            if ($r['codigo'] !== 401 && $r['codigo'] !== 403) break;
        }
        return $r;
    }

    /* Troca a chave do secundário pela do cliente em cada segmento; aceita só
     * linhas de segmento no formato do motor e corrige o espaço depois dos
     * dois-pontos que o motor antigo escrevia (o ExoPlayer recusa). */
    private function reescrever($texto, $token)
    {
        $sai = array();
        foreach (preg_split('/\r?\n/', $texto) as $l) {
            if ($l === '') continue;
            if ($l[0] === '#') {
                $sai[] = preg_replace('/^(#EXT[A-Z-]+): /', '$1:', $l);
                continue;
            }
            $seg = preg_replace('/\?.*$/', '', $l);
            if (!preg_match('#^\d{1,12}/payload\.ts$#', $seg)) continue;
            $sai[] = $seg.($token !== '' ? '?authtoken='.$token : '');
        }
        return implode("\n", $sai)."\n";
    }
}
