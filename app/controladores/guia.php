<?php
declare(strict_types=1);

/* ---------- Guía de inicio · ?p=guia ----------
   Pasos breves según el rol de quien entra. El aviso "¿Primera vez?" sale en el Panel (o en Pedidos
   para la vista operativa) hasta que la persona toca "No volver a mostrar" (ajustes_app guia_oculta_<id>). */

function guia_visible(): bool
{
    $u = usuario();
    return $u && ajuste_app('guia_oculta_' . (int)$u['id'], '') === '';
}

function pagina_guia(string $metodo): void
{
    $u = usuario();
    if ($metodo === 'POST') {
        if (($_POST['accion'] ?? '') === 'ocultar') guardar_ajuste('guia_oculta_' . (int)$u['id'], '1');
        if (($_POST['accion'] ?? '') === 'mostrar') q('DELETE FROM ajustes_app WHERE clave = ?', ['guia_oculta_' . (int)$u['id']]);
        redirigir(($_POST['accion'] ?? '') === 'mostrar' ? '?p=guia' : (puede('dashboard') ? '?p=inicio' : '?p=salidas'));
    }
    $vista_guia = $u['rol'] === 'admin' ? 'admin' : (in_array($u['rol'], ['bodega', 'paqueteria'], true) ? 'operativa' : 'compras');
    vista('guia', ['titulo' => 'Guía de inicio', 'vista_guia' => $vista_guia, 'principal' => es_admin_principal((int)$u['id'])]);
}
