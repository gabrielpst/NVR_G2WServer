<?php defined('INDVR') or exit();

/*
 * G2W Monitor — multiservidor (2026-12).
 *
 * Um servidor PRINCIPAL (login, usuários, grupos, permissões, app) e até
 * MAX_SECUNDARIOS servidores SECUNDÁRIOS (cadastram câmeras e gravam). O app
 * fala só com o principal; o principal repassa ao vivo, gravações, trecho e
 * miniatura de cada secundário ("opção A"). Plano: contexto da Elos,
 * 2026-12-02-g2w-monitor-multiservidor-plano.md.
 *
 * Modo, por arquivo (o php-fpm limpa as variáveis de ambiente):
 *   /etc/g2w/multiservidor.json   {"modo": "secundario"}  (sem arquivo = principal)
 *   /etc/g2w/servidor.chave       no SECUNDÁRIO: "sha256:<hex>" da chave entre
 *                                 servidores (nunca a chave em si)
 * A chave em si fica só no banco do principal (G2WServidores.chave), que
 * escuta apenas em 127.0.0.1. Nada disso vai no código nem na imagem.
 *
 * Ids:
 *  - câmera remota no principal: id próprio a partir de ID_REMOTA_MIN
 *    (G2WCamerasRemotas, AUTO_INCREMENT). Câmera local nunca chega lá.
 *    O mesmo id vale para grupos, câmeras avulsas, app e painel.
 *  - gravação remota: idCâmeraNoPrincipal * MIDIA_FATOR + idDaGravaçãoNoSecundário.
 *    Com o id da câmera dentro, o principal confere a permissão antes de
 *    falar com o secundário, e o secundário confere que a gravação é daquela
 *    câmera. Fica abaixo de 2^53 (o app é JavaScript).
 *
 * Permissão: sempre conferida aqui no principal (podeVer). O secundário só
 * atende quem tem a chave e não tem usuário de cliente.
 */
class G2WMulti
{
    // Linha 2.x = servidor com secundário (decisão do Gabriel, 02/12/2026; a
    // 1.x é a sem secundário). Trocar a cada imagem. PROTOCOLO só sobe quando
    // a conversa entre servidores muda de um jeito que o outro lado precisa
    // saber; campo novo e opcional não sobe o protocolo.
    const VERSAO = '2.0.0-teste1';
    const PROTOCOLO = 1;
    const CAB_PROTOCOLO = 'X-G2W-Interservidor';

    const ID_REMOTA_MIN = 100000;
    const ID_REMOTA_MAX = 999999;
    const MIDIA_FATOR = 1000000000;
    const MAX_SECUNDARIOS = 4;
    const ARQ_CONFIG = '/etc/g2w/multiservidor.json';
    const ARQ_CHAVE = '/etc/g2w/servidor.chave';
    const CABECALHO = 'X-G2W-Servidor-Chave';
    const CHAVE_MIN = 32;
    // sem resposta do secundário há mais que isso = "servidor fora do ar"
    const SEG_FORA = 90;

    private static $config = null;
    private static $tabelas = null;

    // ------------------------------------------------------------- modo

    private static function config()
    {
        if (self::$config !== null) return self::$config;
        $c = array();
        $txt = @file_get_contents(self::ARQ_CONFIG);
        if ($txt !== false) {
            $j = json_decode($txt, true);
            if (is_array($j)) $c = $j;
            else error_log('G2W multiservidor: '.self::ARQ_CONFIG.' inválido; seguindo como principal');
        }
        return self::$config = $c;
    }

    public static function modo()
    {
        $c = self::config();
        return (isset($c['modo']) && $c['modo'] === 'secundario') ? 'secundario' : 'principal';
    }

    public static function ehSecundario() { return self::modo() === 'secundario'; }

    // -------------------------------------------------------------- ids

    private static function inteiroPositivo($v)
    {
        if (is_int($v)) return $v > 0 ? $v : null;
        if (is_string($v) && $v !== '' && strlen($v) <= 18 && ctype_digit($v)) return intval($v);
        return null;
    }

    public static function ehRemota($id)
    {
        $i = self::inteiroPositivo($id);
        return $i !== null && $i >= self::ID_REMOTA_MIN && $i <= self::ID_REMOTA_MAX;
    }

    public static function ehMidiaRemota($id)
    {
        $i = self::inteiroPositivo($id);
        return $i !== null && $i >= self::ID_REMOTA_MIN * self::MIDIA_FATOR;
    }

    /* [idCâmeraNoPrincipal, idGravaçãoNoSecundário] */
    public static function separarMidia($id)
    {
        $i = intval($id);
        return array(intdiv($i, self::MIDIA_FATOR), $i % self::MIDIA_FATOR);
    }

    public static function idMidia($cameraLocal, $midiaRemota)
    {
        $m = intval($midiaRemota);
        if ($m < 1 || $m >= self::MIDIA_FATOR) return null;
        return intval($cameraLocal) * self::MIDIA_FATOR + $m;
    }

    // ----------------------------------------------------------- tabelas

    public static function garantirTabelas()
    {
        if (self::$tabelas !== null) return self::$tabelas;
        try {
            if (count(G2WGestao::q("SHOW TABLES LIKE 'G2WServidores'")) && count(G2WGestao::q("SHOW TABLES LIKE 'G2WCamerasRemotas'"))) {
                return self::$tabelas = true;
            }
            if (self::ehSecundario()) return self::$tabelas = false;
            // chave e token do ao vivo do secundário são segredos: só aqui,
            // nunca em resposta, log ou tela
            G2WGestao::q("CREATE TABLE IF NOT EXISTS G2WServidores (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                nome VARCHAR(60) NOT NULL,
                url VARCHAR(200) NOT NULL,
                chave VARCHAR(128) NOT NULL,
                pin VARCHAR(64) NOT NULL,
                ativo TINYINT(1) NOT NULL DEFAULT 1,
                hls_token VARCHAR(64) NOT NULL DEFAULT '',
                estado VARCHAR(12) NOT NULL DEFAULT 'nunca',
                ultimo_contato INT NOT NULL DEFAULT 0,
                ultimo_erro VARCHAR(200) NOT NULL DEFAULT '',
                criado_em INT NOT NULL,
                UNIQUE KEY nome (nome), UNIQUE KEY url (url)
            ) DEFAULT CHARSET=utf8mb4");
            G2WGestao::q("CREATE TABLE IF NOT EXISTS G2WCamerasRemotas (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                servidor_id INT NOT NULL,
                remoto_id INT NOT NULL,
                nome VARCHAR(100) NOT NULL,
                desativada TINYINT(1) NOT NULL DEFAULT 0,
                estado VARCHAR(12) NOT NULL DEFAULT 'neutro',
                rotulo VARCHAR(60) NOT NULL DEFAULT '',
                no_ar TINYINT(1) NOT NULL DEFAULT 0,
                antiga INT NULL,
                formato VARCHAR(10) NOT NULL DEFAULT 'auto',
                largura INT NOT NULL DEFAULT 0,
                altura INT NOT NULL DEFAULT 0,
                presente TINYINT(1) NOT NULL DEFAULT 1,
                extra TEXT NULL,
                atualizado_em INT NOT NULL,
                UNIQUE KEY remota (servidor_id, remoto_id)
            ) AUTO_INCREMENT=".self::ID_REMOTA_MIN." DEFAULT CHARSET=utf8mb4");
            self::$tabelas = true;
        } catch (Throwable $e) {
            error_log('G2W multiservidor: tabelas indisponiveis: '.$e->getMessage());
            self::$tabelas = false;
        }
        return self::$tabelas;
    }

    /* As tabelas existem? Sem criar (para quem só precisa saber). */
    public static function temTabelas()
    {
        if (self::$tabelas !== null) return self::$tabelas;
        try {
            return count(G2WGestao::q("SHOW TABLES LIKE 'G2WCamerasRemotas'")) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------- servidores

    /* Lista sem segredos (chave, pin e token ficam de fora). */
    public static function servidores()
    {
        if (self::ehSecundario() || !self::temTabelas()) return array();
        $res = array();
        $agora = time();
        $temVersao = (bool)G2WGestao::q("SHOW COLUMNS FROM G2WServidores LIKE 'versao'");
        foreach (G2WGestao::q("SELECT s.id, s.nome, s.url, s.ativo, s.estado, s.ultimo_contato, s.ultimo_erro, s.criado_em,"
                .($temVersao ? " s.versao, s.protocolo," : " '' AS versao, 0 AS protocolo,")."
                (SELECT COUNT(*) FROM G2WCamerasRemotas c WHERE c.servidor_id=s.id AND c.presente=1) AS cameras
                FROM G2WServidores s ORDER BY s.nome") as $s) {
            $res[] = array(
                'id' => intval($s['id']), 'nome' => (string)$s['nome'], 'url' => (string)$s['url'],
                'ativo' => (bool)intval($s['ativo']), 'estado' => self::estadoServidor($s, $agora),
                'ultimo_contato' => intval($s['ultimo_contato']) ?: null, 'ultimo_erro' => (string)$s['ultimo_erro'],
                'cameras' => intval($s['cameras']),
                'versao' => (string)$s['versao'], 'protocolo' => intval($s['protocolo']),
                // protocolo diferente do deste principal: atualizar o mais antigo
                // (regra: primeiro os secundários, depois o principal)
                'versao_diferente' => intval($s['protocolo']) !== self::PROTOCOLO,
            );
        }
        return $res;
    }

    private static function estadoServidor($s, $agora)
    {
        if (!intval($s['ativo'])) return 'desativado';
        if ($s['estado'] === 'chave') return 'chave';
        if (!intval($s['ultimo_contato'])) return 'nunca';
        return ($agora - intval($s['ultimo_contato']) > self::SEG_FORA) ? 'fora' : 'ok';
    }

    private static function servidorComSegredo($id)
    {
        $r = G2WGestao::q("SELECT * FROM G2WServidores WHERE id=?", 'i', array(intval($id)));
        return $r ? $r[0] : null;
    }

    public static function validarUrl($url)
    {
        $url = trim((string)$url);
        $p = parse_url($url);
        if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])
            || isset($p['query']) || isset($p['fragment']) || (isset($p['path']) && $p['path'] !== '' && $p['path'] !== '/')) {
            throw new InvalidArgumentException('Endereço inválido. Use https://<ip ou nome>:<porta>, sem caminho.');
        }
        if (!preg_match('/^[A-Za-z0-9.-]{1,100}$/', $p['host'])) throw new InvalidArgumentException('Endereço com nome inválido.');
        return 'https://'.$p['host'].(isset($p['port']) ? ':'.intval($p['port']) : '');
    }

    public static function validarChave($chave)
    {
        $chave = trim((string)$chave);
        if (strlen($chave) < self::CHAVE_MIN || strlen($chave) > 128 || !preg_match('/^[A-Za-z0-9_-]+$/', $chave)) {
            throw new InvalidArgumentException('Chave inválida: use a chave gerada no secundário (letras, números, - e _; 32 a 128).');
        }
        return $chave;
    }

    /* Cadastra (ou troca a chave de) um secundário. Confere a conexão, a chave
     * e grava a impressão da chave pública TLS dele (o pin): dali em diante o
     * principal só conversa com aquele servidor. Devolve o id. */
    public static function cadastrar($nome, $url, $chave, $id = 0)
    {
        if (self::ehSecundario()) throw new InvalidArgumentException('Este servidor está como secundário.');
        if (!self::garantirTabelas()) throw new RuntimeException('tabelas do multiservidor indisponíveis');
        $nome = trim(preg_replace('/\s+/u', ' ', (string)$nome));
        if ($nome === '' || mb_strlen($nome) > 60 || preg_match('/[\x00-\x1f\x7f<>]/', $nome)) {
            throw new InvalidArgumentException('O nome do servidor deve ter de 1 a 60 caracteres.');
        }
        $url = self::validarUrl($url);
        $chave = self::validarChave($chave);
        if (!$id) {
            $n = G2WGestao::q("SELECT COUNT(*) AS n FROM G2WServidores");
            if (intval($n[0]['n']) >= self::MAX_SECUNDARIOS) {
                throw new InvalidArgumentException('Já há '.self::MAX_SECUNDARIOS.' servidores conectados (o máximo).');
            }
        }

        $pin = self::lerPin($url);
        $teste = self::pedirCru(array('url' => $url, 'chave' => $chave, 'pin' => $pin), 'cameras', array(), array('tempo' => 10));
        if ($teste['codigo'] === 401) throw new InvalidArgumentException('O servidor recusou a chave.');
        if ($teste['codigo'] === 404) throw new InvalidArgumentException('Esse servidor não está configurado como secundário.');
        if ($teste['codigo'] !== 200 || !is_array(json_decode($teste['corpo'], true))) {
            throw new InvalidArgumentException('Não foi possível falar com o servidor ('.($teste['erro'] ?: 'HTTP '.$teste['codigo']).').');
        }

        if ($id) {
            $n = G2WGestao::q("UPDATE G2WServidores SET nome=?, url=?, chave=?, pin=?, hls_token='', estado='nunca' WHERE id=?",
                'ssssi', array($nome, $url, $chave, $pin, intval($id)));
        } else {
            G2WGestao::q("INSERT INTO G2WServidores (nome, url, chave, pin, criado_em) VALUES (?, ?, ?, ?, ?)",
                'ssssi', array($nome, $url, $chave, $pin, time()));
            $r = G2WGestao::q("SELECT id FROM G2WServidores WHERE url=?", 's', array($url));
            $id = intval($r[0]['id']);
        }
        self::sincronizarUm(self::servidorComSegredo($id));
        return intval($id);
    }

    public static function ativar($id, $ativo)
    {
        return G2WGestao::q("UPDATE G2WServidores SET ativo=? WHERE id=?", 'ii', array($ativo ? 1 : 0, intval($id)));
    }

    /* sha256 da chave pública TLS do servidor, em base64 (formato do curl). */
    public static function lerPin($url)
    {
        $ch = curl_init($url.'/login');
        curl_setopt_array($ch, array(
            CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CERTINFO => true,
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
        ));
        curl_exec($ch);
        $info = curl_getinfo($ch, CURLINFO_CERTINFO);
        $erro = curl_error($ch);
        curl_close($ch);
        if (empty($info[0]['Cert'])) throw new InvalidArgumentException('Não foi possível ler o certificado do servidor'.($erro ? ' ('.$erro.')' : '').'.');
        $k = openssl_pkey_get_public($info[0]['Cert']);
        $d = $k ? openssl_pkey_get_details($k) : null;
        if (empty($d['key'])) throw new InvalidArgumentException('Certificado do servidor ilegível.');
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $d['key']));
        return base64_encode(hash('sha256', $der, true));
    }

    // ----------------------------------------------- conversa com o secundário

    /* Pedido ao secundário. $srv precisa de url, chave e pin.
     * $opc: tempo (s), cabecalhos (lista extra), saida (callable: recebe o
     * corpo em pedaços em vez de guardar), cabecalho_cb (callable por linha).
     * Devolve {codigo, corpo, erro, tipo}. */
    public static function pedirCru($srv, $caminho, $params = array(), $opc = array())
    {
        $url = rtrim($srv['url'], '/').'/'.ltrim($caminho, '/');
        if (strpos($caminho, '/') !== 0) $url = rtrim($srv['url'], '/').'/interservidor/'.$caminho;
        if ($params) $url .= '?'.http_build_query($params);
        $cab = array(self::CABECALHO.': '.$srv['chave'], 'Accept-Encoding: identity',
            self::CAB_PROTOCOLO.': '.self::PROTOCOLO.'; '.self::VERSAO);
        if (!empty($opc['cabecalhos'])) $cab = array_merge($cab, $opc['cabecalhos']);
        $ch = curl_init($url);
        $o = array(
            CURLOPT_HTTPHEADER => $cab,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => isset($opc['tempo']) ? intval($opc['tempo']) : 10,
            // certificado autoassinado: a confiança vem do pin gravado no cadastro
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            // conexão parada (secundário travado) não prende o processo do PHP
            CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 70,  // trecho: o secundário monta por até 50 s calado
            CURLOPT_RETURNTRANSFER => empty($opc['saida']),
        );
        if (!empty($srv['pin'])) $o[CURLOPT_PINNEDPUBLICKEY] = 'sha256//'.$srv['pin'];
        if (!empty($opc['saida'])) {
            $saida = $opc['saida'];
            $o[CURLOPT_WRITEFUNCTION] = function ($c, $dado) use ($saida) { return $saida($dado); };
        }
        if (!empty($opc['cabecalho_cb'])) {
            $cb = $opc['cabecalho_cb'];
            $o[CURLOPT_HEADERFUNCTION] = function ($c, $linha) use ($cb) { $cb($linha); return strlen($linha); };
        }
        curl_setopt_array($ch, $o);
        $corpo = curl_exec($ch);
        $codigo = intval(curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
        $tipo = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $erro = $corpo === false ? curl_error($ch) : '';
        curl_close($ch);
        return array('codigo' => $codigo, 'corpo' => is_string($corpo) ? $corpo : '', 'erro' => $erro, 'tipo' => $tipo);
    }

    // ------------------------------------------------------ sincronização

    /* Busca a lista de câmeras de cada secundário ativo e atualiza a cópia
     * local. Roda em laço no fundo (entrypoint); as rotas só leem a tabela. */
    public static function sincronizar()
    {
        if (self::ehSecundario() || !self::temTabelas()) return 0;
        $n = 0;
        foreach (G2WGestao::q("SELECT * FROM G2WServidores WHERE ativo=1") as $s) {
            try { self::sincronizarUm($s); $n++; }
            catch (Throwable $e) { error_log('G2W multiservidor: sincronizar '.intval($s['id']).': '.$e->getMessage()); }
        }
        return $n;
    }

    private static $colunasOk = false;

    /* Colunas acrescentadas depois da primeira versão da tabela. */
    private static function garantirColunas()
    {
        if (self::$colunasOk) return;
        if (!G2WGestao::q("SHOW COLUMNS FROM G2WCamerasRemotas LIKE 'extra'")) {
            G2WGestao::q("ALTER TABLE G2WCamerasRemotas ADD COLUMN extra TEXT NULL AFTER presente");
        }
        if (!G2WGestao::q("SHOW COLUMNS FROM G2WServidores LIKE 'versao'")) {
            G2WGestao::q("ALTER TABLE G2WServidores ADD COLUMN versao VARCHAR(40) NOT NULL DEFAULT '', ADD COLUMN protocolo INT NOT NULL DEFAULT 0");
        }
        self::$colunasOk = true;
    }

    /* Campos do cartão do painel (sem segredo), guardados como JSON. */
    private static function extraDaCamera($c)
    {
        $n = function ($v) { return ($v === null || $v === '' || !is_numeric($v)) ? null : intval($v); };
        return json_encode(array(
            'detalhe' => mb_substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)($c['detalhe'] ?? '')), 0, 300),
            'ultima' => $n($c['ultima'] ?? null), 'gravando' => !empty($c['gravando']),
            'imagem_ts' => $n($c['imagem_ts'] ?? null), 'retencao_dias' => $n($c['retencao_dias'] ?? null),
            'bytes' => isset($c['bytes']) && is_numeric($c['bytes']) ? floatval($c['bytes']) : 0.0,
            'mais_antiga' => $n($c['mais_antiga'] ?? null),
        ), JSON_UNESCAPED_UNICODE);
    }

    private static function sincronizarUm($s)
    {
        if (!$s) return;
        self::garantirColunas();
        $id = intval($s['id']);
        $r = self::pedirCru($s, 'cameras', array(), array('tempo' => 15));
        $j = ($r['codigo'] === 200) ? json_decode($r['corpo'], true) : null;
        if (!is_array($j) || !isset($j['cameras']) || !is_array($j['cameras'])) {
            $estado = ($r['codigo'] === 401) ? 'chave' : 'fora';
            $erro = $r['erro'] ?: ('HTTP '.$r['codigo']);
            if ($r['codigo'] === 401) $erro = 'chave recusada pelo secundário';
            G2WGestao::q("UPDATE G2WServidores SET estado=?, ultimo_erro=? WHERE id=?", 'ssi', array($estado, mb_substr($erro, 0, 200), $id));
            return;
        }
        $agora = time();
        $vistos = array();
        foreach ($j['cameras'] as $c) {
            $rid = isset($c['id']) ? intval($c['id']) : 0;
            if ($rid < 1 || $rid >= self::ID_REMOTA_MIN) continue;
            $vistos[] = $rid;
            $nome = mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', (string)($c['nome'] ?? ''))), 0, 100);
            if ($nome === '') $nome = 'Câmera '.$rid;
            $estado = in_array($c['estado'] ?? '', array('ok', 'erro', 'alerta', 'desativada', 'neutro'), true) ? $c['estado'] : 'neutro';
            $formato = preg_match('/^[a-z0-9_:-]{1,10}$/', (string)($c['formato'] ?? '')) ? $c['formato'] : 'auto';
            G2WGestao::q("INSERT INTO G2WCamerasRemotas (servidor_id, remoto_id, nome, desativada, estado, rotulo, no_ar, antiga, formato,
                    largura, altura, presente, extra, atualizado_em)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
                ON DUPLICATE KEY UPDATE nome=VALUES(nome), desativada=VALUES(desativada), estado=VALUES(estado), rotulo=VALUES(rotulo),
                    no_ar=VALUES(no_ar), antiga=VALUES(antiga), formato=VALUES(formato), largura=VALUES(largura), altura=VALUES(altura),
                    presente=1, extra=VALUES(extra), atualizado_em=VALUES(atualizado_em)",
                'iisissiisiisi', array($id, $rid, $nome, empty($c['desativada']) ? 0 : 1, $estado,
                    mb_substr((string)($c['rotulo'] ?? ''), 0, 60), empty($c['no_ar']) ? 0 : 1,
                    isset($c['antiga']) && $c['antiga'] !== null ? intval($c['antiga']) : null, $formato,
                    intval($c['largura'] ?? 0), intval($c['altura'] ?? 0), self::extraDaCamera($c), $agora));
        }
        // câmera que saiu do secundário: some da lista, mas o id fica (grupos e
        // avulsas voltam a valer se ela reaparecer com o mesmo id lá)
        if ($vistos) {
            G2WGestao::q("UPDATE G2WCamerasRemotas SET presente=0 WHERE servidor_id=? AND remoto_id NOT IN (".implode(',', array_map('intval', $vistos)).")", 'i', array($id));
        } else {
            G2WGestao::q("UPDATE G2WCamerasRemotas SET presente=0 WHERE servidor_id=?", 'i', array($id));
        }
        // versão que o secundário informa (secundário antigo não manda: fica vazio/0)
        $versao = isset($j['servidor']['versao']) && preg_match('/^[0-9A-Za-z.+-]{1,40}$/', (string)$j['servidor']['versao']) ? (string)$j['servidor']['versao'] : '';
        $protocolo = isset($j['servidor']['protocolo']) ? intval($j['servidor']['protocolo']) : 0;
        G2WGestao::q("UPDATE G2WServidores SET estado='ok', ultimo_contato=?, ultimo_erro='', versao=?, protocolo=? WHERE id=?",
            'isii', array($agora, $versao, $protocolo, $id));
    }

    // ----------------------------------------------------- câmeras remotas

    /* Câmeras remotas (presentes), com o estado do servidor. Sem segredos. */
    public static function cameras($soAtivos = true)
    {
        if (self::ehSecundario() || !self::temTabelas()) return array();
        $agora = time();
        $res = array();
        foreach (G2WGestao::q("SELECT c.*, s.nome AS servidor, s.ativo, s.estado AS s_estado, s.ultimo_contato
                FROM G2WCamerasRemotas c JOIN G2WServidores s ON s.id=c.servidor_id
                WHERE c.presente=1".($soAtivos ? " AND s.ativo=1" : "")." ORDER BY s.nome, c.nome") as $c) {
            $res[] = self::linhaCamera($c, $agora);
        }
        return $res;
    }

    public static function camera($id)
    {
        if (!self::ehRemota($id) || self::ehSecundario() || !self::temTabelas()) return null;
        $r = G2WGestao::q("SELECT c.*, s.nome AS servidor, s.ativo, s.estado AS s_estado, s.ultimo_contato
            FROM G2WCamerasRemotas c JOIN G2WServidores s ON s.id=c.servidor_id
            WHERE c.id=? AND c.presente=1 AND s.ativo=1", 'i', array(intval($id)));
        return $r ? self::linhaCamera($r[0], time()) : null;
    }

    private static function linhaCamera($c, $agora)
    {
        $fora = !intval($c['ultimo_contato']) || ($agora - intval($c['ultimo_contato']) > self::SEG_FORA) || $c['s_estado'] !== 'ok';
        $desativada = (bool)intval($c['desativada']);
        if ($fora) {
            $estado = 'erro'; $rotulo = 'Servidor fora do ar'; $no_ar = false;
        } else {
            $estado = (string)$c['estado']; $rotulo = (string)$c['rotulo']; $no_ar = (bool)intval($c['no_ar']);
        }
        return array(
            'id' => intval($c['id']), 'nome' => (string)$c['nome'], 'servidor_id' => intval($c['servidor_id']),
            'servidor' => (string)$c['servidor'], 'remoto_id' => intval($c['remoto_id']),
            'desativada' => $desativada, 'estado' => $estado, 'rotulo' => $rotulo, 'no_ar' => $no_ar,
            'servidor_fora' => $fora, 'antiga' => $c['antiga'] === null ? null : intval($c['antiga']),
            'formato' => (string)$c['formato'], 'largura' => intval($c['largura']), 'altura' => intval($c['altura']),
            'extra' => self::lerExtra(isset($c['extra']) ? $c['extra'] : null, $fora),
        );
    }

    private static function lerExtra($json, $fora)
    {
        $e = is_string($json) ? json_decode($json, true) : null;
        $e = (is_array($e) ? $e : array()) + array('detalhe' => '', 'ultima' => null, 'gravando' => false, 'imagem_ts' => null,
            'retencao_dias' => null, 'bytes' => 0.0, 'mais_antiga' => null);
        if ($fora) { $e['detalhe'] = 'O principal não recebe resposta deste servidor. Ele continua gravando sozinho se só a ligação caiu.'; $e['gravando'] = false; }
        return $e;
    }

    // --------------------------------------------- repasse para o painel web

    /* Gravações de um dia de câmera remota, no formato de G2WGestao::gravacoesDoDia
     * + primeiro_dia, com os ids traduzidos. Lança InvalidArgumentException. */
    public static function diaRemoto($camId, $dia)
    {
        $cam = self::camera($camId);
        $srv = $cam ? self::servidorDaCamera($cam) : null;
        if (!$cam || !$srv) throw new InvalidArgumentException('Câmera não encontrada.');
        if ($cam['servidor_fora']) throw new InvalidArgumentException('O servidor desta câmera está fora do ar.');
        $r = self::pedirCru($srv, 'dia', array('camera' => $cam['remoto_id'], 'dia' => $dia), array('tempo' => 15));
        $j = ($r['codigo'] === 200) ? json_decode($r['corpo'], true) : null;
        if (!is_array($j) || !isset($j['trechos']) || !is_array($j['trechos'])) throw new InvalidArgumentException('O servidor desta câmera não respondeu.');
        $trechos = array();
        foreach ($j['trechos'] as $t) {
            $mid = self::idMidia($camId, $t['id'] ?? 0);
            if (!$mid) continue;
            $trechos[] = array('id' => $mid, 'inicio' => intval($t['inicio'] ?? 0), 'fim' => intval($t['fim'] ?? 0),
                'bytes' => isset($t['bytes']) && is_numeric($t['bytes']) ? floatval($t['bytes']) : null, 'aberto' => !empty($t['aberto']));
        }
        $dt = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) ? $v : null; };
        return array('inicio_dia' => intval($j['inicio_dia'] ?? 0), 'fim_dia' => intval($j['fim_dia'] ?? 0), 'trechos' => $trechos,
            'primeiro_dia' => $dt($j['primeiro_dia'] ?? null), 'agora' => intval($j['agora'] ?? time()), 'hoje' => $dt($j['hoje'] ?? null));
    }

    /* Entrega (com Range) a gravação remota. A permissão sobre a câmera já
     * foi conferida por quem chama. Devolve false se não deu. */
    public static function enviarMidia($idCompleto)
    {
        list($camId, $midia) = self::separarMidia($idCompleto);
        $cam = self::camera($camId);
        $srv = $cam ? self::servidorDaCamera($cam) : null;
        if (!$cam || !$srv || $cam['servidor_fora'] || $midia < 1) return false;
        session_write_close();
        return self::repassar($srv, 'midia', array('camera' => $cam['remoto_id'], 'id' => $midia),
            array('Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges'));
    }

    /* Entrega a foto recente da câmera remota. Devolve false se não deu. */
    public static function enviarMiniatura($camId)
    {
        $cam = self::camera($camId);
        $srv = $cam ? self::servidorDaCamera($cam) : null;
        if (!$cam || !$srv || $cam['servidor_fora']) return false;
        session_write_close();
        $r = self::pedirCru($srv, 'miniatura', array('camera' => $cam['remoto_id']), array('tempo' => 20));
        if ($r['codigo'] !== 200 || strpos($r['tipo'], 'image/jpeg') !== 0) return false;
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, no-store');
        header('Content-Length: '.strlen($r['corpo']));
        echo $r['corpo'];
        return true;
    }

    /* A permissão de câmera remota, sempre decidida aqui no principal.
     *  - administrador: vê;
     *  - grupos ligados: só se a câmera está num grupo dele ou é avulsa dele;
     *  - grupos desligados: ninguém além do administrador. Câmera remota
     *    nunca entra na lista de bloqueio (varchar 255, e o motor local não a
     *    conhece), e "lista vazia = vê tudo" daria as câmeras de outro cliente
     *    a todo usuário antigo (achado no teste do S4, 02/12: 179 de 180).
     *    Liberar câmera remota exige grupo ou avulsa, sempre de propósito. */
    public static function podeVer($user, $id)
    {
        if (!self::camera($id)) return false;
        $u = is_object($user) ? $user->info : $user;
        if (empty($u['id'])) return false;
        if (!empty($u['access_setup'])) return true;
        if (!G2WGestao::gruposLigados()) return false;
        $p = G2WGestao::permitidasPorTabela(array(intval($u['id'])));
        return isset($p[intval($u['id'])][intval($id)]);
    }

    /* Câmeras remotas que o usuário pode ver. */
    public static function camerasDoUsuario($user)
    {
        $res = array();
        foreach (self::cameras() as $c) if (self::podeVer($user, $c['id'])) $res[] = $c;
        return $res;
    }

    /* Ids remotos válidos de uma lista (para grupos e avulsas). */
    public static function filtrarIds(array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($i) {
            return $i >= G2WMulti::ID_REMOTA_MIN && $i <= G2WMulti::ID_REMOTA_MAX;
        })));
        if (!$ids || !self::temTabelas()) return array();
        return array_map('intval', array_column(G2WGestao::q("SELECT id FROM G2WCamerasRemotas WHERE id IN (".implode(',', $ids).")"), 'id'));
    }

    // ------------------------------------------------------------- repasse

    /* Servidor (com segredo) da câmera remota, ou null. */
    public static function servidorDaCamera($cam)
    {
        $s = self::servidorComSegredo($cam['servidor_id']);
        return ($s && intval($s['ativo'])) ? $s : null;
    }

    /* Repassa ao cliente, em fluxo, a resposta de um pedido ao secundário:
     * código, só os cabeçalhos de $deixar e o corpo. Repassa o Range do
     * cliente. Devolve false se o secundário não respondeu nada (quem chama
     * manda o erro); true se algo já foi enviado. */
    public static function repassar($srv, $caminho, $params, $deixar, $tempo = 0)
    {
        $deixar = array_map('strtolower', $deixar);
        $comecou = false;
        $cab = array();
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=\d*-\d*$/', $_SERVER['HTTP_RANGE'])) {
            $cab[] = 'Range: '.$_SERVER['HTTP_RANGE'];
        }
        while (ob_get_level() > 0) ob_end_clean();
        ignore_user_abort(false);
        set_time_limit(0);
        $r = self::pedirCru($srv, $caminho, $params, array(
            'tempo' => $tempo, 'cabecalhos' => $cab,
            'cabecalho_cb' => function ($linha) use ($deixar, &$comecou) {
                $linha = rtrim($linha, "\r\n");
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linha, $m)) { http_response_code(intval($m[1])); return; }
                $p = strpos($linha, ':');
                if ($p === false) return;
                $nome = strtolower(trim(substr($linha, 0, $p)));
                if (in_array($nome, $deixar, true)) header(trim(substr($linha, 0, $p)).': '.trim(substr($linha, $p + 1)));
            },
            'saida' => function ($dado) use (&$comecou) {
                $comecou = true;
                echo $dado;
                flush();
                return connection_aborted() ? 0 : strlen($dado);
            },
        ));
        return $comecou || ($r['codigo'] > 0);
    }

    /* Token do ao vivo no secundário (do Admin de lá). Guardado no banco do
     * principal; renovado quando o secundário recusa. */
    public static function tokenHls($srv, $renovar = false)
    {
        if (!$renovar && preg_match('/^[0-9a-f]{40}$/', (string)$srv['hls_token'])) return $srv['hls_token'];
        $r = self::pedirCru($srv, 'hls-token', array(), array('tempo' => 8));
        $j = ($r['codigo'] === 200) ? json_decode($r['corpo'], true) : null;
        if (!is_array($j) || !isset($j['token']) || !preg_match('/^[0-9a-f]{40}$/', (string)$j['token'])) return null;
        G2WGestao::q("UPDATE G2WServidores SET hls_token=? WHERE id=?", 'si', array($j['token'], intval($srv['id'])));
        return $j['token'];
    }
}
