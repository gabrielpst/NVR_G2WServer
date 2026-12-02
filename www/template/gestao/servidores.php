<?php defined('INDVR') or exit();
/* G2W 2026-12, multiservidor: aba "Servidores" (secundários conectados). */
$h = array('G2WGestao', 'h');
$rotulos = array('ok' => array('ok', 'No ar'), 'fora' => array('erro', 'Fora do ar'), 'chave' => array('erro', 'Chave recusada'),
    'nunca' => array('alerta', 'Ainda sem resposta'), 'desativado' => array('desativada', 'Desligado'));
$por_servidor = array();
foreach ($remotas as $c) $por_servidor[$c['servidor_id']][] = $c;
?>
<div class="titulo-com-acao">
    <h1 class="titulo-pagina">Servidores</h1>
    <?php if ($modo === 'principal' && count($servidores) < $maximo) { ?><button type="button" class="botao botao-principal" id="novo-servidor">Conectar servidor</button><?php } ?>
</div>

<?php if ($modo === 'secundario') { ?>
<section class="bloco">
    <p class="intro">Este é um servidor <strong>secundário</strong>: ele cadastra e grava as câmeras dele, e quem mostra essas câmeras aos usuários é o servidor principal. Usuários, grupos e o aplicativo ficam no principal.</p>
</section>
<?php } else { ?>
<p class="intro">Servidores secundários gravam as câmeras deles e este servidor (o principal) mostra essas câmeras no painel e no aplicativo. Quem vê cada câmera é decidido aqui, pelos grupos. Até <?php echo intval($maximo); ?> servidores.</p>

<section class="bloco" aria-label="Servidores conectados">
    <?php if (!$servidores) { ?><p class="vazio">Nenhum servidor conectado. Use “Conectar servidor”.</p><?php } ?>
    <ul class="lista-servidores">
    <?php foreach ($servidores as $s) { $r = isset($rotulos[$s['estado']]) ? $rotulos[$s['estado']] : array('neutro', $s['estado']); ?>
        <li class="cartao linha-servidor" data-servidor="<?php echo $s['id']; ?>" data-nome="<?php echo $h($s['nome']); ?>" data-url="<?php echo $h($s['url']); ?>">
            <h2><?php echo $h($s['nome']); ?></h2>
            <p class="estado estado-<?php echo $h($r[0]); ?>"><span class="ponto" aria-hidden="true"></span><?php echo $h($r[1]); ?></p>
            <p><span class="rotulo">Endereço</span> <code><?php echo $h($s['url']); ?></code></p>
            <p><span class="rotulo">Câmeras</span> <?php echo intval($s['cameras']); ?> · <span class="rotulo">Última resposta</span> <?php echo $h(G2WGestao::quando($s['ultimo_contato'])); ?></p>
            <p><span class="rotulo">Versão</span> <?php echo $s['versao'] !== '' ? $h($s['versao']) : 'não informada (versão antiga)'; ?> · <span class="rotulo">Este servidor</span> <?php echo $h(G2WMulti::VERSAO); ?></p>
            <?php if ($s['versao_diferente'] && $s['estado'] === 'ok') { ?><p class="nota">A conversa entre os dois servidores está em versões diferentes. Atualize primeiro os secundários e depois o principal.</p><?php } ?>
            <?php if ($s['ultimo_erro'] !== '' && $s['estado'] !== 'ok') { ?><p class="nota">Último erro: <?php echo $h($s['ultimo_erro']); ?></p><?php } ?>
            <?php if (!empty($por_servidor[$s['id']])) { ?>
            <p class="nota"><?php echo $h(implode(', ', array_column($por_servidor[$s['id']], 'nome'))); ?> — <a href="/gestao/cameras#remotas">ver nas câmeras</a></p>
            <?php } ?>
            <div class="acoes">
                <button type="button" class="botao botao-leve" data-trocar-chave="<?php echo $s['id']; ?>">Trocar chave ou endereço</button>
                <button type="button" class="botao botao-leve<?php echo $s['ativo'] ? ' botao-perigo' : ''; ?>" data-ativo="<?php echo $s['ativo'] ? 0 : 1; ?>" data-servidor-ativo="<?php echo $s['id']; ?>"><?php echo $s['ativo'] ? 'Desligar' : 'Ligar'; ?></button>
            </div>
        </li>
    <?php } ?>
    </ul>
</section>

<dialog id="dlg-servidor" class="dialogo" aria-labelledby="dlg-servidor-t">
    <form method="dialog" data-form-servidor autocomplete="off" novalidate>
        <h2 id="dlg-servidor-t">Conectar servidor</h2>
        <input type="hidden" name="id">
        <div class="campo">
            <label for="s-nome">Nome</label>
            <input id="s-nome" name="nome" type="text" required maxlength="60" placeholder="Ex.: Matriz">
        </div>
        <div class="campo">
            <label for="s-url">Endereço do servidor secundário</label>
            <input id="s-url" name="url" type="text" inputmode="url" spellcheck="false" autocapitalize="off" required maxlength="200" placeholder="https://172.16.10.2:7001" aria-describedby="s-url-ajuda">
            <small id="s-url-ajuda">Endereço na rede interna. O secundário não deve ficar aberto na internet.</small>
        </div>
        <div class="campo">
            <label for="s-chave">Chave entre servidores</label>
            <input id="s-chave" name="chave" type="password" required maxlength="128" autocomplete="new-password" spellcheck="false" autocapitalize="off" aria-describedby="s-chave-ajuda">
            <small id="s-chave-ajuda">Gerada no secundário pelo suporte. Fica guardada só neste servidor e nunca é mostrada de novo.</small>
        </div>
        <p class="erro-form" role="alert" hidden></p>
        <div class="dialogo-acoes">
            <button type="button" class="botao" data-fechar>Cancelar</button>
            <button type="submit" class="botao botao-principal">Conectar</button>
        </div>
    </form>
</dialog>
<?php } ?>
