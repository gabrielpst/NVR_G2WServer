<?php 

class devices extends Controller {
	public $info;
	public $cards;
    public $ipCameras;

    public function __construct(){
        parent::__construct();
		$this->chAccess('devices');
        // G2W 2026-11: o tipo 'devices' deixa passar qualquer usuário logado
        // (o aplicativo lê a lista de câmeras por aqui, em XML). Quem não é
        // administrador só pode isso: ler a lista em XML ou JSON, e com os
        // campos reduzidos (ver camposDoUsuario). A tela e toda alteração
        // ficam para o administrador.
        $this->admin = (bool)intval($this->user->info['access_setup']);
        if (!$this->admin) {
            $leitura = ($_SERVER['REQUEST_METHOD'] === 'GET') && ($this->reqXML() || $this->reqJSON());
            if (!$leitura) {
                if ($_SERVER['REQUEST_METHOD'] === 'GET') { header('Location: /aovivo'); exit; }
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                die(json_encode(array('ok' => false, 'erro' => 'Só o administrador pode alterar câmeras.'), JSON_UNESCAPED_UNICODE));
            }
        }
    }

    private $admin = false;

    /* O que a lista de câmeras entrega a quem não é administrador: o que o
     * aplicativo usa e nada de endereço, caminho ou ajuste da câmera. */
    private function camposDoUsuario($prop)
    {
        return in_array($prop, array('id', 'device_name', 'protocol', 'resolutionX', 'resolutionY', 'status', 'disabled'), true);
    }

    public function getData()
    {

        $this->ipCameras = new StdClass();
        $this->ipCameras->arr = array();
        $this->ipCameras->ok = Array();
        $this->ipCameras->disabled = Array();
		$this->getCards();
        $this->getIpCameras();


        $this->setView('ajax.devices');
        $devices = new StdClass();

        $devices->info = $this->info;
        $devices->cards = $this->cards;
        $devices->ipCameras = $this->ipCameras;

        $this->view->devices = $devices;

        if ($this->reqJSON()) {
	        $this->Makejson();
            die();
        }

        if ($this->reqXML()) {
            $this->MakeXML();
            die();
        }
    }

    public function postPortName()
    {
        $stat = false;
        $msg = '';

        $id = Inp::post('id');
        if ($id) {
            $device_name = Inp::post('device_name');
            if (empty($device_name)) {
                $stat = false;
                $msg = NO_DEVICE_NAME;
            } else {
                $ch_name = data::query("SELECT * FROM Devices WHERE device_name='".$device_name."' AND id<>'".$id."'");
                if (empty($ch_name)) {
                    $stat = data::query("UPDATE Devices SET device_name='".$device_name."' WHERE id='{$id}'", true);
                    if ($stat) {
                        $stat = 3;
                        $msg = Array();
                        $msg[] = Array(
                            'name' => 'deviceChangeNameSuccess',
                        );
                        Reply::ajaxDie($stat, $msg);
                    }
                } else {
                    $stat = false;
                    $msg = EXIST_NAME;
                }
            }
        }

        data::responseJSON($stat, $msg);
    }

    private function getCards()
    {
		$cards = data::query("SELECT card_id FROM AvailableSources GROUP BY card_id");
		$this->info['total_devices'] = 0;
		if (!$cards) {
            return false;
        } else {
            foreach ($cards as $key => $card){
                $this->cards[$card['card_id']] = new card($card['card_id']);
                $this->info['total_devices'] += count($this->cards[$card['card_id']]->cameras);
            }

        }
	}
	private function getIpCameras(){
		$info = data::query("SELECT * FROM Devices WHERE protocol in ('IP-RTSP', 'IP-MJPEG', 'IP')");

        $this->setView('devices.camera');

		foreach ($info as $key => $device) {
			$options = (!empty($_GET['XML'])) ? array('no_c_check' => true) : false;
            $item = new ipCamera($device['id'], $options);

            $this->view->device = $item;
            $this->ipCameras->arr[$key] = $item;

            $status = strtolower($item->info['status']);
            array_push($this->ipCameras->$status, $this->renderView());
		}
		$this->info['total_devices'] += count($this->ipCameras->ok);
		$this->info['total_devices'] += count($this->ipCameras->disabled);
	}
/**
 * Estado de cada câmera para as listas em XML e JSON: id => estado (ok, erro,
 * alerta, desativada ou neutro), rótulo e se está no ar. A regra é a de
 * G2WGestao::cameras(), a mesma do painel /gestao.
 */
/**
 * G2W 2026-12, multiservidor: câmeras de outros servidores para a lista, só
 * as que o usuário pode ver (regra do principal) e só campos sem segredo.
 */
private function remotas($user) {
    $res = array();
    try {
        foreach (G2WMulti::camerasDoUsuario($user) as $c) {
            $res[] = array(
                'id' => $c['id'],
                'device_name' => $c['nome'],
                'protocol' => 'G2W-REMOTA',
                'resolutionX' => $c['largura'],
                'resolutionY' => $c['altura'],
                'status' => $c['desativada'] ? 'disabled' : 'OK',
                'disabled' => $c['desativada'] ? '1' : '0',
                'estado' => $c['desativada'] ? 'desativada' : $c['estado'],
                'estado_rotulo' => $c['desativada'] ? 'Desativada' : $c['rotulo'],
                'no_ar' => $c['no_ar'],
                'oldest_recording' => $c['antiga'] === null ? 'NULL' : (new DateTime('@'.$c['antiga']))->format('c'),
                'servidor' => $c['servidor'],
                // o app mostra "servidor fora do ar" em vez de só "fora do ar"
                'motivo' => $c['servidor_fora'] ? 'servidor_fora' : '',
            );
        }
    } catch (Throwable $e) {
        error_log('G2W multiservidor: lista remota: '.$e->getMessage());
    }
    return $res;
}

private function estadosDasCameras() {
    $estados = array();
    foreach (G2WGestao::cameras() as $c) {
        $estados[$c['id']] = array(
            'estado' => $c['estado']['nivel'],
            'rotulo' => $c['estado']['rotulo'],
            'no_ar' => $c['no_ar'],
        );
    }
    return $estados;
}

public function MakeXML() {
    $this_user = new user('id', $_SESSION['id']);
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\" \x3f>\n<devices>\n";
    $devices = array();
    if (!empty($this->cards)) {
        foreach($this->cards as $card_id => $card) {
            $devices = array_merge($devices, $card->cameras);
        }
    }
    if (!empty($this->ipCameras->arr))
        $devices = array_merge($devices, $this->ipCameras->arr);

    $short_props = array('protocol', 'device_name', 'resolutionX', 'resolutionY');
    $block_props = array('rtsp_password', 'rtsp_username');
    $estados = $this->estadosDasCameras();

    foreach($devices as $device) {
        if (isset($device->info['id']) and 
            !$this_user->camPermission($device->info['id']))
            continue;

        $xml .= '  <device';
        if (!empty($device->info['id']))
            $xml .= ' id="' . $device->info['id'].'"';
        $xml .= ">\n";

        foreach ($device->info as $prop => $val) {
            if (isset($_GET['short']) and
                !in_array($prop, $short_props))
                continue;

            if (in_array($prop, $block_props) || is_array($prop) || is_array($val))
                continue;
            if (!$this->admin && !$this->camposDoUsuario($prop)) continue;
            $xml .= "    <$prop>".htmlspecialchars($val)."</$prop>\n";
        }

        // G2W 2026-11: estado real da câmera, o mesmo do painel /gestao.
        // <status> acima continua como era ("OK" = não desativada), para os
        // aplicativos que já o leem; quem quer saber se há imagem lê estes.
        if (!empty($device->info['id']) && isset($estados[intval($device->info['id'])])) {
            $e = $estados[intval($device->info['id'])];
            $xml .= "    <estado>".htmlspecialchars($e['estado'])."</estado>\n";
            $xml .= "    <estado_rotulo>".htmlspecialchars($e['rotulo'])."</estado_rotulo>\n";
            $xml .= "    <no_ar>".($e['no_ar'] ? '1' : '0')."</no_ar>\n";
        }

        // Add oldest recording date
        if (!empty($device->info['id'])) {
            $result = data::query("SELECT MIN(start) as oldest 
                                 FROM Media 
                                 WHERE device_id = ".intval($device->info['id'])." AND archive=0 AND filepath<>''"); // G2W 2026-11: archive=1 = arquivo já apagado pela limpeza do motor
            
            if ($result[0]['oldest'] === NULL) {
                $xml .= "    <oldest_recording>NULL</oldest_recording>\n";
            } else {
                $date = new DateTime('@' . $result[0]['oldest']);
                $xml .= "    <oldest_recording>" . $date->format('c') . "</oldest_recording>\n";
            }
        }

        $xml .= "  </device>\n";
    }
    // G2W 2026-12, multiservidor: câmeras de outros servidores que o usuário
    // pode ver, no mesmo formato (o app não sabe a diferença)
    if (!isset($_GET['short'])) {
        foreach ($this->remotas($this_user) as $d) {
            $xml .= '  <device id="'.$d['id'].'">'."\n";
            foreach ($d as $prop => $val) {
                if (is_bool($val)) $val = $val ? '1' : '0';
                $xml .= "    <$prop>".htmlspecialchars((string)$val)."</$prop>\n";
            }
            $xml .= "  </device>\n";
        }
    }
    $xml .= "</devices>";
    header('Content-type: text/xml');
    print $xml;
}
public function MakeJSON() {
    $this_user = new user('id', $_SESSION['id']);
    $devices = array();
    if (!empty($this->cards)) {
        foreach ($this->cards as $card_id => $card) {
            $devices = array_merge($devices, $card->cameras);
        }
    }
    if (!empty($this->ipCameras->arr))
        $devices = array_merge($devices, $this->ipCameras->arr);

    $json_data = array('devices' => array());

    $short_props = array('protocol', 'device_name', 'resolutionX', 'resolutionY');
    $block_props = array('rtsp_password', 'rtsp_username');
    $estados = $this->estadosDasCameras();

    foreach ($devices as $device) {
        if (isset($device->info['id']) && !$this_user->camPermission($device->info['id']))
            continue;

        $device_data = array();
        if (!empty($device->info['id']))
            $device_data['id'] = $device->info['id'];

        foreach ($device->info as $prop => $val) {
            if (isset($_GET['short']) && !in_array($prop, $short_props))
                continue;

            if (in_array($prop, $block_props) || is_array($prop) || is_array($val))
                continue;
            if (!$this->admin && !$this->camposDoUsuario($prop)) continue;

            $device_data[$prop] = $val;
        }

        // Add oldest recording date
        if (!empty($device->info['id'])) {
            $result = data::query("SELECT MIN(start) as oldest 
                                 FROM Media 
                                 WHERE device_id = ".intval($device->info['id'])." AND archive=0 AND filepath<>''"); // G2W 2026-11: archive=1 = arquivo já apagado pela limpeza do motor
            
            if ($result[0]['oldest'] === NULL) {
                $device_data['oldest_recording'] = "NULL";
            } else {
                $date = new DateTime('@' . $result[0]['oldest']);
                $device_data['oldest_recording'] = $date->format('c');
            }
        }

        // G2W 2026-11: mesmos campos novos da lista em XML
        if (!empty($device->info['id']) && isset($estados[intval($device->info['id'])])) {
            $e = $estados[intval($device->info['id'])];
            $device_data['estado'] = $e['estado'];
            $device_data['estado_rotulo'] = $e['rotulo'];
            $device_data['no_ar'] = $e['no_ar'];
        }

        $json_data['devices'][] = $device_data;
    }
    if (!isset($_GET['short'])) {
        foreach ($this->remotas($this_user) as $d) $json_data['devices'][] = $d;
    }

    header('Content-type: application/json');
    echo json_encode($json_data, JSON_PRETTY_PRINT);
    }
}
