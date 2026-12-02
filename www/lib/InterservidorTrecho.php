<?php defined('INDVR') or exit();

/* G2W multiservidor (2026-12): o /media/trecho de sempre, no SECUNDÁRIO,
 * entregue como o administrador deste servidor. Só é carregado por
 * ajax/interservidor.php depois de conferida a chave entre servidores; a
 * permissão do usuário final foi conferida no principal. */
class interservidorTrecho extends mediaTrecho
{
    public function __construct($adminId)
    {
        Controller::__construct();
        $this->user = new user('id', intval($adminId));
        $this->travaPorUsuario = false;
    }
}
