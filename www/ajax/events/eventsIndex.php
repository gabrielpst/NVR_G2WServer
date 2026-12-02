<?php

class eventsIndex extends Controller {

    public function __construct()
    {
        parent::__construct();
        $this->chAccess('backup');
    }

    // This function handles API endpoint /events/ used by client app.
    public function getData()
    {
        $current_user = $this->user;

        // G2W 2026-12, multiservidor: gravações de câmera de outro servidor
        if (isset($_GET['device_id']) && G2WMulti::ehRemota($_GET['device_id'])) {
            $this->eventosRemotos(intval($_GET['device_id']));
            return;
        }
        //$number_of_recs =  data::query("SELECT COUNT(*) as n From EventsCam");
        //$memory_limit = intval(max($number_of_recs[0]['n']/20000,1)*256).'M';
        //ini_set('memory_limit', $memory_limit);

        $events_portion = 5000;

        $query = "SELECT EventsCam.*, Media.size AS media_size, Media.start, Media.end, Devices.device_name, ((Media.size>0 OR Media.end=0) AND Media.filepath!='' AND Media.archive=0) AS media_available, ".
            "IFNULL(TIMESTAMPDIFF(SECOND, Media.start, Media.end), 0) AS media_duration ".
            "FROM EventsCam ".
            "LEFT JOIN Media ON (EventsCam.media_id=Media.id) ".
            "LEFT JOIN Devices ON (EventsCam.device_id=Devices.id) ".
            // G2W 2026-11: archive=1 = gravação que a limpeza do motor já tirou
            // do disco (o motor marca EventsCam e Media). Sem isto o app pintava
            // na barra horas que não existem mais e não conseguia tocar.
            "WHERE EventsCam.archive=0 AND (EventsCam.media_id IS NULL OR (Media.archive=0 AND Media.filepath!='')) AND ";


        if (isset($_GET['beforeId']))
            $query .= "EventsCam.id < " . ((int)$_GET['beforeId']) . " AND ";
        if (isset($_GET['afterId']))
            $query .= "EventsCam.id > " . ((int)$_GET['afterId']) . " AND ";
        if (isset($_GET['id']))
            $query .= "EventsCam.id = " . ((int)$_GET['id']) . " AND ";
        if (isset($_GET['device_id']))
            $query .= "EventsCam.device_id = " . ((int)$_GET['device_id']) . " AND ";
        if (isset($_GET['device_name']))
            $query .= "Devices.device_name = " . ((int)$_GET['device_name']) . " AND ";
        if (isset($_GET['startTime']) && isset($_GET['endTime']))
            // $query .= " EventsCam.time BETWEEN " . strtotime($_GET['startTime']). " AND " . strtotime($_GET['endTime']) ;
            // StartTime & EndTime format example : 2021-02-19T22:05:18-06:00
            $query .= " EventsCam.time >= " . strtotime($_GET['startTime']) . " AND EventsCam.time <= " . strtotime($_GET['endTime']) . " AND ";

        if (empty($current_user->data[0]['access_device_list'])){
            $current_user->data[0]['access_device_list'] = '-1';
        }

        $query .= "EventsCam.device_id NOT IN ({$current_user->data[0]['access_device_list']}) ";
        $query .= "ORDER BY EventsCam.id DESC ";

        $requested_limit = (isset($_GET['limit']) ? (int)$_GET['limit'] : -1);
        // if ($requested_limit < 1)
        // 	$requested_limit = 15000; // #1015 - have a strict maximum to keep the server from running out of memory
        // if ($requested_limit > 0)
        // 	$query .= "LIMIT ".$requested_limit;




        # Output header for this feed
        header('Content-Type: application/json');

        $data = array();

        $data['title'] = 'Bluecherry Events for ' . $_SERVER['SERVER_NAME'];

        if (isset($events) && $events) {
            $curevent = current($events);
            $lastupdate = date(DATE_ATOM, $curevent['time']);
        } else {
            $lastupdate = date(DATE_ATOM);
        }

        $data['updated'] = $lastupdate;

        // XXX Need to generate this per-server
        $data['id'] = 'urn:uuid:60a76c80-d399-11d9-b93C-0003939e0af6';

        $data['link'] = array(
            'rel' => 'self',
            'type' => 'application/json',
            'href' => 'http://' . $_SERVER['SERVER_NAME'] . '/events/'
        );

        $data['generator'] = array(
            'uri' => 'http://www.bluecherrydvr.com/atom.html',
            'version' => '1.0',
            'content' => 'BluecherryDVR Events Atom Generator'
        );

        $entries = array();

        $offset = 0;
        while (true) {
            $limit = min($requested_limit, $events_portion);

            if ($limit < 0) {
                $limit = $events_portion;
            }

            $events = data::query($query . ' LIMIT ' . $limit . ' OFFSET ' . $offset);

            foreach ($events as $item) {
                if (!$current_user->camPermission($item['device_id'])) {
                    continue;
                }

                $entry = array(
                    'id' => 'http://' . $_SERVER['SERVER_NAME'] . '/events/?id=' . $item['id'],
                    'title' => $item['level_id'] . ': ' . $item['type_id'] . ' event on device ' . $item['device_name'],
                    'published' => date(DATE_ATOM, $item['time'])
                );

                if (!empty($item['length'])) {
                    if ($item['length'] > 0) {
                        $entry['updated'] = date(DATE_ATOM, $item['time'] + $item['length']);
                    }
                }

                $entry['category'] = array(
                    'scheme' => 'http://www.bluecherrydvr.com/atom.html',
                    'term' => $item['device_id'] . '/' . $item['level_id'] . '/' . $item['type_id']
                );

                if (!empty($item['media_id']) && $item['media_available']) {
                    $entry['content'] = array(
                        'media_id' => $item['media_id'],
                        'media_size' => $item['media_size'],
                        'media_duration' => $item['media_duration'],
                        'content' => (!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/media/request.php?id=' . $item['media_id']
                    );
                }

                $entries[] = $entry;
            }

            if (count($events) < $events_portion) {
                break;
            }

            $offset += $events_portion;
        }

        $data['entry'] = $entries;

        echo json_encode($data, JSON_PRETTY_PRINT);

    }

    /* Mesmo formato da lista local; ids de gravação no formato do principal
     * (G2WMulti::idMidia). Exige startTime e endTime (o app sempre manda). */
    private function eventosRemotos($camId)
    {
        header('Content-Type: application/json');
        $vazio = array('title' => 'Bluecherry Events for ' . $_SERVER['SERVER_NAME'], 'updated' => date(DATE_ATOM), 'entry' => array());
        if (!$this->user->camPermission($camId)) { echo json_encode($vazio); return; }
        $cam = G2WMulti::camera($camId);
        $srv = $cam ? G2WMulti::servidorDaCamera($cam) : null;
        $ini = isset($_GET['startTime']) ? strtotime($_GET['startTime']) : false;
        $fim = isset($_GET['endTime']) ? strtotime($_GET['endTime']) : false;
        if (!$cam || !$srv || $ini === false || $fim === false) { echo json_encode($vazio); return; }
        if ($cam['servidor_fora']) {
            http_response_code(503);
            echo json_encode(array('erro' => 'Servidor da câmera fora do ar.') + $vazio);
            return;
        }
        $r = G2WMulti::pedirCru($srv, 'eventos', array('camera' => $cam['remoto_id'], 'inicio' => max(0, $ini), 'fim' => max(0, $fim)), array('tempo' => 20));
        $j = ($r['codigo'] === 200) ? json_decode($r['corpo'], true) : null;
        if (!is_array($j) || !isset($j['eventos']) || !is_array($j['eventos'])) {
            http_response_code(502);
            echo json_encode(array('erro' => 'O servidor da câmera não respondeu.') + $vazio);
            return;
        }
        $base = (!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
        $entries = array();
        foreach ($j['eventos'] as $e) {
            $t = intval($e['time'] ?? 0);
            $nivel = preg_replace('/[^a-z0-9_-]/i', '', (string)($e['level_id'] ?? ''));
            $tipo = preg_replace('/[^a-z0-9_-]/i', '', (string)($e['type_id'] ?? ''));
            $entry = array(
                'id' => 'http://' . $_SERVER['SERVER_NAME'] . '/events/?id=' . $camId . '-' . intval($e['id'] ?? 0),
                'title' => $nivel . ': ' . $tipo . ' event on device ' . $cam['nome'],
                'published' => date(DATE_ATOM, $t),
            );
            if (intval($e['length'] ?? 0) > 0) $entry['updated'] = date(DATE_ATOM, $t + intval($e['length']));
            $entry['category'] = array('scheme' => 'http://www.bluecherrydvr.com/atom.html', 'term' => $camId . '/' . $nivel . '/' . $tipo);
            $mid = empty($e['media_id']) ? null : G2WMulti::idMidia($camId, $e['media_id']);
            if ($mid && !empty($e['media_available'])) {
                $entry['content'] = array(
                    'media_id' => $mid,
                    'media_size' => intval($e['media_size'] ?? 0),
                    'media_duration' => intval($e['media_duration'] ?? 0),
                    'content' => $base . '/media/request.php?id=' . $mid,
                );
            }
            $entries[] = $entry;
        }
        $vazio['entry'] = $entries;
        echo json_encode($vazio, JSON_PRETTY_PRINT);
    }

    public function postData()
    {
        echo '123';
    }
}

