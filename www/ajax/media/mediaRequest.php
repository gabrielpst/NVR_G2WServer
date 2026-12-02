<?php

include_once lib_path . 'lib.php';

class mediaRequest extends Controller {
	
    public function __construct()
    {
        parent::__construct();
		$this->chAccess('basic');
    }

    /* G2W 2026-11: com Basic (app e desktop) e com cookie, esta rota só
     * olhava se a câmera estava liberada. Passou a olhar também, como o
     * /media/trecho: usuário desativado (sem site e sem aplicativo) não
     * recebe nada, e gravação (arquivo e foto de gravação) exige o direito
     * "Gravações" (access_backup). A miniatura do ao vivo (livesnapshot) não
     * exige "Gravações": é ao vivo. Administrador passa sempre. */
    private function negado($motivo)
    {
        header('HTTP/1.1 403 Forbidden');
        die('<error>'.$motivo.'</error>');
    }

    private function exigirAtivo()
    {
        $u = $this->user->info;
        if (!intval($u['access_setup']) && !intval($u['access_web']) && !intval($u['access_remote']))
            $this->negado('E: user is disabled');
    }

    private function exigirGravacoes()
    {
        $u = $this->user->info;
        if (!intval($u['access_setup']) && !intval($u['access_backup']))
            $this->negado('E: no permission for recordings');
    }

    public function getData()
    {
        session_write_close();
        $this->exigirAtivo();

        #live snapshot API — quadro recente da câmera (atualizado pelo
        # snapshot-updater a cada ~2min), independente de gravação. É o que a
        # grade do app usa como miniatura: sem gravação, a screenshot do último
        # trecho gravado não existe e a miniatura ficava preta. Serve o JPEG
        # pré-gerado; se ainda não houver (updater não passou por essa câmera),
        # faz um grab único de fallback. Ver misc/snapshots/.
        if (!empty($_GET['mode']) && $_GET['mode']=='livesnapshot'){
            $id = (!empty($_GET['id'])) ? intval($_GET['id']) : 0;
            $id or requestError('E: camera ID is required');
            // permissão por câmera (mesmo esquema do MJPEG/screenshot)
            $this->user->camPermission($id) or requestError('E: no permission for this camera');

            // G2W 2026-12, multiservidor: foto da câmera de outro servidor
            if (G2WMulti::ehRemota($id)) $this->miniaturaRemota($id);

            require_once('/usr/share/bluecherry/snapshots/snapshot-lib.php');
            $snap = bc_snap_path($id);

            if (!file_exists($snap)) {
                // fallback: primeira vez / updater atrasado — grab único (lento,
                // ~3s, só até o updater assumir). Precisa da linha da câmera.
                $cam = data::getObject('Devices', 'id', $id);
                if (!empty($cam[0])) {
                    bc_snap_grab(bc_snap_rtsp_url($cam[0]), $snap, 15, bc_snap_filtro(G2WGestao::formatoDe($id)));
                }
            }
            file_exists($snap) or requestError('E: snapshot not available yet');
            header('Content-Type: image/jpeg');
            header('Cache-Control: no-cache');
            readfile($snap);
            exit();
        }

        #screenshot API
        if (!empty($_GET['mode']) && $_GET['mode']=='screenshot'){
            $this->exigirGravacoes();
	
        	$device_id = (!empty($_GET['device_id'])) ? intval($_GET['device_id']) : false;
        	$event_id = (!empty($_GET['id'])) ? intval($_GET['id']) : false;
        	(!empty($device_id) || !empty($event_id)) or die('E: Event ID or camera ID is required to get a screenshot.');
	
        	$event = (empty($event_id)) ? data::query("SELECT id, filepath FROM Media WHERE device_id='{$device_id}' AND filepath IS NOT NULL ORDER BY id DESC LIMIT 1") : data::getObject('Media', 'id', $event_id);
		!empty($event) or requestError('E: Requested event does not exist');
	
        	$event = $event[0];
		!empty($event['filepath']) or requestError('E: No media is associated with this event.');
		// G2W 2026-11: a permissão por câmera não era conferida aqui (quem
		// tinha uma câmera bloqueada via a imagem trocando o id).
		$shot_dev = data::query("SELECT device_id FROM Media WHERE id=".intval($event['id']));
		(!empty($shot_dev) && $this->user->camPermission($shot_dev[0]['device_id'])) or requestError('E: no permission for this camera');
	
//        	$path_to_image = str_replace('mkv', 'jpg', $event['filepath']);
		$path_to_image = str_replace('mp4', 'jpg', $event['filepath']);
		file_exists($path_to_image) or requestError('E: Screenshot for this event was not found');
        	header('content-type:image/jpeg');
        	readfile($path_to_image);
        	exit();
        }

        $this->exigirGravacoes();

        if (empty($_GET['id']))
        	requestError('No ID sent');

        $id = intval($_GET['id']);

        // G2W 2026-12, multiservidor: gravação de câmera de outro servidor. O
        // id carrega a câmera (ver G2WMulti): a permissão é conferida aqui e o
        // secundário confere que a gravação é daquela câmera.
        if (G2WMulti::ehMidiaRemota($_GET['id'])) $this->midiaRemota($_GET['id']);

        mb_http_output("pass");

        
        #	requestError('Could not open database');
        $db = database::getInstance();

        $events = $db->fetchAll("SELECT * FROM Media WHERE id=" . intval($id));
        if (empty($events))
        	requestError('Could not retrieve media for '.$id);

        $item = $events[0];

        // G2W 2026-11: conferir a permissão por câmera antes de entregar o
        // arquivo (antes bastava estar logado e trocar o id).
        $this->user->camPermission($item['device_id']) or requestError('E: no permission for this camera');

        // G2W 2026-11: gravação arquivada (a limpeza do motor apagou o arquivo)
        // ou arquivo que sumiu: 404 claro, em vez de erro na leitura.
        if (!empty($item['archive']) || empty($item['filepath']) || !is_file($item['filepath'])) {
            header('HTTP/1.1 404 Not Found');
            die('<error>E: recording no longer available</error>');
        }

        dl_file_resumable($item['filepath']);

    }

    private function miniaturaRemota($id)
    {
        $cam = G2WMulti::camera($id);
        $srv = $cam ? G2WMulti::servidorDaCamera($cam) : null;
        if (!$cam || !$srv || $cam['servidor_fora']) requestError('E: snapshot not available yet');
        $r = G2WMulti::pedirCru($srv, 'miniatura', array('camera' => $cam['remoto_id']), array('tempo' => 20));
        if ($r['codigo'] !== 200 || strpos($r['tipo'], 'image/jpeg') !== 0) requestError('E: snapshot not available yet');
        header('Content-Type: image/jpeg');
        header('Cache-Control: no-cache');
        echo $r['corpo'];
        exit();
    }

    private function midiaRemota($idCompleto)
    {
        list($camId, $midia) = G2WMulti::separarMidia($idCompleto);
        if (!G2WMulti::ehRemota($camId) || $midia < 1) requestError('Could not retrieve media for '.intval($idCompleto));
        $this->user->camPermission($camId) or requestError('E: no permission for this camera');
        $cam = G2WMulti::camera($camId);
        $srv = $cam ? G2WMulti::servidorDaCamera($cam) : null;
        if (!$cam || !$srv) requestError('Could not retrieve media for '.intval($idCompleto));
        if ($cam['servidor_fora']) { header('HTTP/1.1 503 Service Unavailable'); die('<error>E: camera server offline</error>'); }
        $ok = G2WMulti::repassar($srv, 'midia', array('camera' => $cam['remoto_id'], 'id' => $midia),
            array('Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges', 'Content-Disposition'));
        if (!$ok) { header('HTTP/1.1 502 Bad Gateway'); die('<error>E: camera server did not answer</error>'); }
        exit();
    }
}


function requestError($message)
{
	header('HTTP/1.1 404 Media request error');
	die('<error>'.$message.'</error>');
}

function dl_file_resumable($file)
{
	if (!is_file($file))
		requestError('File does not exist!');

	$size = filesize($file);
	$fileinfo = pathinfo($file);

	$filename = $fileinfo['basename'];
	#$file_extension = strtolower($path_info['extension']);
	$ctype = 'video/mpeg';

	if (isset($_SERVER['HTTP_RANGE'])) {
		list($size_unit, $range_orig) =
			explode('=', $_SERVER['HTTP_RANGE'], 2);

		if ($size_unit == 'bytes') {
			$ranges = explode(',', $range_orig, 2);
			$range = $ranges[0];
			$extra_ranges = isset($ranges[1]) ? $ranges[1] : null;
		} else {
			$range = '-';
		}
	} else {
		$range = '-';
	}

	// Figure out download piece from range (if set)
	list($seek_start, $seek_end) = explode('-', $range, 2);

	// Set start and end based on range (if set), else set defaults.
	// Also check for invalid ranges.
	$seek_end = (empty($seek_end)) ? ($size - 1) :
		min(abs(intval($seek_end)),($size - 1));
	$seek_start = (empty($seek_start) ||
		$seek_end < abs(intval($seek_start))) ? 0 :
			max(abs(intval($seek_start)),0);

        // Only send partial content header if downloading a piece of the file
	// (IE workaround)
	if ($seek_start > 0 || $seek_end < ($size - 1))
		header('HTTP/1.1 206 Partial Content');

	header('Accept-Ranges: bytes');
	header('Content-Range: bytes '.$seek_start.'-'.$seek_end.'/'.$size);
	header('Content-Type: ' . $ctype);
	header('Content-Disposition: attachment; filename="' . $filename . '"');
	header('Content-Length: '.($seek_end - $seek_start + 1));

	// Open the file
	$fp = fopen($file, 'rb');

	if (!$fp)
		exit;

	// Seek to start of missing part
	fseek($fp, $seek_start);

	// Start buffered download
	while(!feof($fp)) {
		// Reset time limit for big files
		set_time_limit(0);
		print(fread($fp, 1024*8));
		flush();
		ob_flush();
	}

	fclose($fp);
	exit;
}

