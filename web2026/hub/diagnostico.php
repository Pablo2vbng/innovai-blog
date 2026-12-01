<?php
// innovAI Hub · diagnóstico técnico OBJETIVO de la web de un posible cliente.
// Todo lo que devuelve sale de peticiones reales hechas en el momento desde el servidor:
// nada se deduce ni se inventa. Cada resultado guarda una copia en hub-data/diagnosticos/.
declare(strict_types=1);

const DIAG_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

function diag_get(string $url, int $timeout = 15, bool $follow = true, ?string $ua = null): array {
    $ch = curl_init($url);
    $hdrs = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 8,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => $ua ?? DIAG_UA,
        CURLOPT_ENCODING => '', CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept-Language: es-ES,es;q=0.9'],
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdrs) { $p = strpos($h, ':'); if ($p) $hdrs[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1)); return strlen($h); },
    ]);
    $body = curl_exec($ch);
    $r = ['url' => $url, 'ok' => $body !== false, 'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
          'final_url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), 'redirecciones' => (int)curl_getinfo($ch, CURLINFO_REDIRECT_COUNT),
          'tiempo_s' => round((float)curl_getinfo($ch, CURLINFO_TOTAL_TIME), 2), 'error' => $body === false ? curl_error($ch) : '',
          'headers' => $hdrs, 'body' => $body === false ? '' : (string)$body];
    curl_close($ch);
    return $r;
}

function diag_norm(string $u): string {
    $u = trim($u);
    if ($u === '') throw new InvalidArgumentException('Falta la web');
    if (!preg_match('~^https?://~i', $u)) $u = 'https://' . $u;
    $p = parse_url($u);
    if (empty($p['host']) || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $p['host'])) throw new InvalidArgumentException("Web no válida: $u");
    $ip = gethostbyname($p['host']);
    if ($ip === $p['host']) return $u; // no resuelve: se informa luego
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new InvalidArgumentException('Dirección no permitida');
    return $u;
}

function diag_ssl(string $host): array {
    $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $fp = @stream_socket_client("ssl://$host:443", $en, $es, 8, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return ['https_disponible' => false, 'error' => $es];
    $cert = stream_context_get_params($fp)['options']['ssl']['peer_certificate'] ?? null; fclose($fp);
    if (!$cert) return ['https_disponible' => true];
    $i = openssl_x509_parse($cert);
    $hasta = (int)($i['validTo_time_t'] ?? 0);
    $alt = (string)($i['extensions']['subjectAltName'] ?? '');
    $valido_nombre = (bool)preg_match('/DNS:(\*\.)?' . preg_quote(preg_replace('/^www\./', '', $host), '/') . '\b/i', $alt) || stripos($alt, "DNS:$host") !== false;
    return ['https_disponible' => true, 'emisor' => $i['issuer']['O'] ?? ($i['issuer']['CN'] ?? ''), 'caduca' => $hasta ? date('Y-m-d', $hasta) : '',
            'dias_para_caducar' => $hasta ? (int)floor(($hasta - time()) / 86400) : null, 'cubre_el_dominio' => $valido_nombre];
}

function diag_text(DOMNode $n): string { return trim(preg_replace('/\s+/u', ' ', $n->textContent)); }

function diag_html(string $html, string $base): array {
    $out = [];
    libxml_use_internal_errors(true);
    $d = new DOMDocument();
    $d->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    $x = new DOMXPath($d);
    $one = fn(string $q) => ($n = $x->query($q)->item(0)) ? trim((string)$n->nodeValue) : '';
    $out['idioma'] = $one('//html/@lang');
    $t = $one('//title'); $out['titulo'] = $t; $out['titulo_longitud'] = mb_strlen($t);
    $md = $one('//meta[translate(@name,"DESCRIPTION","description")="description"]/@content');
    $out['meta_descripcion'] = $md; $out['meta_descripcion_longitud'] = mb_strlen($md);
    $out['meta_robots'] = $one('//meta[translate(@name,"ROBOTS","robots")="robots"]/@content');
    $out['noindex'] = stripos($out['meta_robots'], 'noindex') !== false;
    $out['canonical'] = $one('//link[@rel="canonical"]/@href');
    $out['viewport_movil'] = $one('//meta[@name="viewport"]/@content');
    $out['generador'] = $one('//meta[@name="generator"]/@content');
    $out['favicon'] = $one('//link[contains(@rel,"icon")]/@href') !== '';
    $out['h1'] = array_slice(array_map('diag_text', iterator_to_array($x->query('//h1'))), 0, 5);
    $out['n_h2'] = $x->query('//h2')->length;
    $out['open_graph'] = ['titulo' => $one('//meta[@property="og:title"]/@content'), 'imagen' => $one('//meta[@property="og:image"]/@content')];
    $imgs = $x->query('//img'); $sinalt = 0; foreach ($imgs as $i) if (trim($i->getAttribute('alt')) === '') $sinalt++;
    $out['imagenes'] = $imgs->length; $out['imagenes_sin_alt'] = $sinalt;
    $out['formularios'] = $x->query('//form')->length;
    $out['iframes_mapa_google'] = $x->query('//iframe[contains(@src,"google.com/maps") or contains(@src,"maps.google")]')->length;
    // texto visible
    foreach ($x->query('//script|//style|//noscript|//svg') as $n) $n->parentNode->removeChild($n);
    $parts = []; foreach ($x->query('//body//text()') as $tn) { $v = trim($tn->nodeValue); if ($v !== '') $parts[] = $v; }
    $txt = trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    $out['palabras_visibles'] = count(preg_split('/\s+/u', $txt, -1, PREG_SPLIT_NO_EMPTY));
    // enlaces
    $host = strtolower((string)parse_url($base, PHP_URL_HOST)); $hostB = preg_replace('/^www\./', '', $host);
    $int = []; $ext = 0; $tel = []; $mail = []; $wa = []; $redes = []; $mapas = 0;
    foreach ($x->query('//a[@href]') as $a) {
        $h = trim($a->getAttribute('href'));
        if (stripos($h, 'tel:') === 0) { $tel[] = preg_replace('/[^\d+]/', '', substr($h, 4)); continue; }
        if (stripos($h, 'mailto:') === 0) { $mail[] = strtolower(strtok(substr($h, 7), '?')); continue; }
        if (preg_match('~(wa\.me|api\.whatsapp\.com|web\.whatsapp\.com)~i', $h)) { $wa[] = $h; continue; }
        if (preg_match('~https?://(www\.|[a-z]{2}-[a-z]{2}\.|m\.)?(instagram\.com|facebook\.com|fb\.com|linkedin\.com|tiktok\.com|youtube\.com|youtu\.be|x\.com|twitter\.com|pinterest\.[a-z.]+)/[^\s"\']*~i', $h, $m)) {
            $red = strtolower($m[2]); $red = ['fb.com' => 'facebook.com', 'youtu.be' => 'youtube.com', 'twitter.com' => 'x.com'][$red] ?? $red;
            if (!preg_match('~/(sharer|share|intent|dialog)~i', $h)) $redes[$red][] = $h; continue;
        }
        if (preg_match('~(google\.[a-z.]+/maps|maps\.app\.goo\.gl|goo\.gl/maps|g\.page)~i', $h)) { $mapas++; continue; }
        $ph = strtolower((string)parse_url($h, PHP_URL_HOST));
        if ($ph === '' || preg_replace('/^www\./', '', $ph) === $hostB) { $p = parse_url($h, PHP_URL_PATH) ?: '/'; if ($h[0] !== '#') $int[$p] = 1; }
        else $ext++;
    }
    foreach ($redes as $k => $v) $redes[$k] = array_values(array_unique($v));
    $out['enlaces_internos_distintos'] = count($int); $out['enlaces_externos'] = $ext;
    $out['telefonos_enlace_tel'] = array_values(array_unique($tel));
    preg_match_all('/(?<![\d])(?:\+34[\s.]?)?[6789]\d{2}[\s.]?\d{2,3}[\s.]?\d{2,3}[\s.]?\d{0,3}(?![\d])/u', $txt, $pm);
    $out['telefonos_en_texto'] = array_values(array_unique(array_filter(array_map(fn($s) => preg_replace('/\D/', '', $s), $pm[0]), fn($s) => strlen(preg_replace('/^34/', '', $s)) === 9)));
    preg_match_all('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $txt, $em);
    $out['emails'] = array_values(array_unique(array_merge($mail, array_map('strtolower', $em[0]))));
    $out['whatsapp'] = array_values(array_unique($wa));
    $out['redes_enlazadas'] = $redes;
    $out['enlaces_a_google_maps'] = $mapas;
    preg_match_all('/(?:©|&copy;|copyright)\s*(?:\d{4}\s*[-–]\s*)?(\d{4})/iu', $txt . ' ' . $html, $cy);
    $out['anio_copyright'] = $cy[1] ? max(array_map('intval', $cy[1])) : null;
    preg_match('/\b(\d{5})\b[^.]{0,40}(?:Valencia|València|Alicante|Castell)/iu', $txt, $cp); $out['codigo_postal_visible'] = $cp[1] ?? '';
    $out['texto_inicio_muestra'] = mb_substr($txt, 0, 600);
    return $out;
}

function diag_jsonld(string $html): array {
    preg_match_all('~<script[^>]+application/ld\+json[^>]*>(.*?)</script>~is', $html, $m);
    $tipos = []; $negocio = null;
    $walk = function ($n) use (&$walk, &$tipos, &$negocio) {
        if (!is_array($n)) return;
        if (isset($n['@type'])) {
            foreach ((array)$n['@type'] as $t) $tipos[] = (string)$t;
            $ts = implode(',', (array)$n['@type']);
            $noNeg = preg_match('/^(PostalAddress|WebSite|WebPage|BreadcrumbList|ListItem|ImageObject|SearchAction|EntryPoint|Person|Article|BlogPosting|CollectionPage|ItemList|Offer|ContactPoint|GeoCoordinates|OpeningHoursSpecification|AggregateRating|Review|Rating|ReadAction|Product|Thing)$/i', $ts);
            if (!$negocio && !$noNeg && (isset($n['address']) || isset($n['telephone']) || preg_match('/Business|Organization|Store|Restaurant|Dentist|Clinic|Shop|Agency|Hotel|Medical|Legal|Contractor|Physician|Salon|Repair|Gym|Service/i', $ts))) {
                $a = $n['address'] ?? []; $a = is_array($a) ? $a : ['streetAddress' => (string)$a];
                $negocio = ['tipo' => $ts, 'nombre' => $n['name'] ?? '', 'telefono' => $n['telephone'] ?? '',
                    'direccion' => trim(implode(', ', array_filter([$a['streetAddress'] ?? '', $a['postalCode'] ?? '', $a['addressLocality'] ?? ''], 'is_string'))),
                    'horario' => isset($n['openingHoursSpecification']) || isset($n['openingHours']), 'geo' => isset($n['geo']),
                    'sameAs' => array_values((array)($n['sameAs'] ?? [])), 'valoracion' => $n['aggregateRating'] ?? null];
            }
        }
        foreach ($n as $v) if (is_array($v)) $walk($v);
    };
    $errores = 0;
    foreach ($m[1] as $j) { $d = json_decode(html_entity_decode(trim($j)), true); if ($d === null) { $errores++; continue; } $walk($d); }
    return ['bloques' => count($m[1]), 'con_error' => $errores, 'tipos' => array_values(array_unique($tipos)), 'negocio' => $negocio];
}

function diag_cms(string $html, array $h): array {
    $s = [];
    $map = ['WordPress' => '~wp-content/|wp-includes/~', 'Wix' => '~static\.wixstatic\.com|wix\.com~', 'Shopify' => '~cdn\.shopify\.com~', 'Squarespace' => '~squarespace~i',
            'PrestaShop' => '~prestashop~i', 'Joomla' => '~/media/jui/|joomla~i', 'Jimdo' => '~jimdo~i', 'Webnode' => '~webnode~i', 'GoDaddy' => '~godaddy|secureserver~i',
            'Elementor' => '~elementor~', 'Divi' => '~et_pb_|divi~i', 'WooCommerce' => '~woocommerce~', 'Webflow' => '~webflow~i', 'Google Sites' => '~sites\.google~'];
    foreach ($map as $k => $re) if (preg_match($re, $html)) $s[] = $k;
    $an = [];
    if (preg_match_all('~G-[A-Z0-9]{6,12}~', $html, $g)) $an[] = 'Google Analytics 4 (' . implode(',', array_unique($g[0])) . ')';
    if (preg_match('~GTM-[A-Z0-9]{4,9}~', $html, $g)) $an[] = 'Google Tag Manager (' . $g[0] . ')';
    if (preg_match('~UA-\d{4,10}-\d+~', $html)) $an[] = 'Universal Analytics (antiguo, ya no funciona)';
    if (preg_match('~connect\.facebook\.net/[^"\']*fbevents|fbq\(~', $html)) $an[] = 'Píxel de Meta';
    if (preg_match('~(cookiebot|cookieyes|complianz|cookie-law-info|onetrust|iubenda|borlabs|cookie-notice|moove_gdpr|cmplz)~i', $html, $c)) $an[] = 'Banner de cookies (' . $c[1] . ')';
    return ['plataforma' => $s, 'servidor' => $h['server'] ?? '', 'x_powered_by' => $h['x-powered-by'] ?? '', 'medicion_y_cookies' => $an];
}

function diag_robots(string $origin): array {
    $r = diag_get($origin . '/robots.txt', 10);
    if (diag_blq($r)) return ['existe' => null, 'no_comprobado' => 'el servidor bloqueó la consulta (HTTP ' . $r['status'] . ')'];
    if ($r['status'] !== 200 || stripos($r['headers']['content-type'] ?? 'text/plain', 'html') !== false) return ['existe' => false, 'status' => $r['status']];
    $bots = ['Googlebot', 'Bingbot', 'GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'Google-Extended', 'PerplexityBot', 'ClaudeBot', 'Applebot-Extended', 'CCBot'];
    $groups = []; $gi = -1; $prevUa = false; $sitemaps = [];
    foreach (preg_split('/\R/', $r['body']) as $l) {
        $l = trim(preg_replace('/#.*/', '', $l)); if ($l === '' || !str_contains($l, ':')) continue;
        [$k, $v] = array_map('trim', explode(':', $l, 2)); $k = strtolower($k);
        if ($k === 'sitemap') { $sitemaps[] = $v; continue; }
        if ($k === 'user-agent') {
            if (!$prevUa) { $groups[] = ['ua' => [], 'rules' => []]; $gi = count($groups) - 1; }
            $groups[$gi]['ua'][] = strtolower($v); $prevUa = true; continue;
        }
        $prevUa = false;
        if (($k === 'disallow' || $k === 'allow') && $gi >= 0) $groups[$gi]['rules'][] = [$k, $v];
    }
    $estado = [];
    foreach ($bots as $b) {
        $g = null; foreach ($groups as $gr) if (in_array(strtolower($b), $gr['ua'] ?? [], true)) $g = $gr;
        if (!$g) foreach ($groups as $gr) if (in_array('*', $gr['ua'] ?? [], true)) $g = $gr;
        $bloq = false; foreach ($g['rules'] ?? [] as [$k, $v]) { if ($k === 'disallow' && $v === '/') $bloq = true; if ($k === 'allow' && $v === '/') $bloq = false; }
        $estado[$b] = $bloq ? 'BLOQUEADO' : 'permitido';
    }
    return ['existe' => true, 'bots' => $estado, 'sitemaps_declarados' => $sitemaps, 'contenido' => mb_substr($r['body'], 0, 1500)];
}

function diag_sitemap(string $origin, array $declarados): array {
    $cands = array_merge($declarados, [$origin . '/sitemap.xml', $origin . '/sitemap_index.xml', $origin . '/wp-sitemap.xml']);
    $blq = false;
    foreach (array_unique($cands) as $u) {
        $r = diag_get($u, 12); if (diag_blq($r)) { $blq = true; continue; }
        if ($r['status'] !== 200 || !str_contains($r['body'], '<')) continue;
        if (!preg_match('~<(urlset|sitemapindex)~i', $r['body'])) continue;
        $urls = 0; $last = '';
        $leer = function ($xml) use (&$urls, &$last) { $urls += preg_match_all('~<url>~i', $xml); if (preg_match_all('~<lastmod>([^<]+)</lastmod>~i', $xml, $m)) foreach ($m[1] as $d) if (strcmp(substr($d, 0, 10), $last) > 0) $last = substr($d, 0, 10); };
        if (preg_match('~<sitemapindex~i', $r['body'])) {
            preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~i', $r['body'], $m);
            foreach (array_slice($m[1], 0, 8) as $s) { $x = diag_get(html_entity_decode($s), 12); if ($x['status'] === 200) $leer($x['body']); }
            if (preg_match_all('~<lastmod>([^<]+)</lastmod>~i', $r['body'], $mm)) foreach ($mm[1] as $d) if (strcmp(substr($d, 0, 10), $last) > 0) $last = substr($d, 0, 10);
            return ['existe' => true, 'url' => $u, 'tipo' => 'índice', 'sub_sitemaps' => count($m[1]), 'urls_contadas' => $urls, 'ultima_modificacion' => $last];
        }
        $leer($r['body']);
        return ['existe' => true, 'url' => $u, 'urls' => $urls, 'ultima_modificacion' => $last];
    }
    return $blq ? ['existe' => null, 'no_comprobado' => 'el servidor bloqueó la consulta'] : ['existe' => false];
}

function diag_blq(array $r): bool { return in_array($r['status'], [401, 403, 406, 429, 503], true) || $r['status'] === 0; }

function diag_wayback(string $host): array {
    $h = preg_replace('/^www\./', '', $host);
    $r = diag_get('https://web.archive.org/cdx/search/cdx?url=' . urlencode($h) . '&output=json&limit=1&fl=timestamp', 12, true, 'innovAI-diagnostico');
    $d = json_decode($r['body'], true);
    $ts = $d[1][0] ?? '';
    $r2 = diag_get('https://web.archive.org/cdx/search/cdx?url=' . urlencode($h) . '&output=json&limit=-1&fl=timestamp', 12, true, 'innovAI-diagnostico');
    $d2 = json_decode($r2['body'], true); $ts2 = $d2[1][0] ?? (is_array($d2) ? ($d2[count($d2) - 1][0] ?? '') : '');
    $f = fn($t) => $t ? substr($t, 0, 4) . '-' . substr($t, 4, 2) . '-' . substr($t, 6, 2) : '';
    return ['primera_copia_archivada' => $f($ts), 'ultima_copia_archivada' => $f($ts2), 'fuente' => 'web.archive.org', 'ojo' => 'Es la primera vez que se archivó ESTE DOMINIO; pudo tener antes otro dueño. No lo uses como antigüedad del negocio.', 'consultado' => $r['status'] === 200];
}

function diag_pagespeed(string $url): array {
    $key = diag_key();
    $api = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?strategy=mobile&locale=es&url=' . urlencode($url)
         . '&category=performance&category=seo&category=accessibility&category=best-practices' . ($key ? '&key=' . urlencode($key) : '');
    $r = diag_get($api, 70, true, 'innovAI-diagnostico');
    $j = json_decode($r['body'], true);
    if (!isset($j['lighthouseResult'])) return ['ok' => false, 'error' => $j['error']['message'] ?? ($r['error'] ?: 'HTTP ' . $r['status'])];
    $L = $j['lighthouseResult']; $c = $L['categories']; $a = $L['audits'];
    $pt = fn($k) => isset($c[$k]['score']) ? (int)round($c[$k]['score'] * 100) : null;
    $crux = $j['loadingExperience']['metrics'] ?? [];
    return ['ok' => true, 'fuente' => 'Google PageSpeed Insights (móvil)', 'rendimiento' => $pt('performance'), 'seo' => $pt('seo'), 'accesibilidad' => $pt('accessibility'), 'buenas_practicas' => $pt('best-practices'),
        'lcp' => $a['largest-contentful-paint']['displayValue'] ?? '', 'cls' => $a['cumulative-layout-shift']['displayValue'] ?? '', 'tbt' => $a['total-blocking-time']['displayValue'] ?? '',
        'peso_total' => $a['total-byte-weight']['displayValue'] ?? '',
        'datos_usuarios_reales' => $crux ? array_map(fn($m) => $m['category'] ?? '', $crux) : 'sin datos (poco tráfico)',
        'fallos_seo' => array_values(array_map(fn($k) => $a[$k]['title'] ?? $k, array_filter(array_keys($a), fn($k) => isset($c['seo']['auditRefs']) && in_array($k, array_column($c['seo']['auditRefs'], 'id'), true) && ($a[$k]['score'] ?? 1) !== null && ($a[$k]['score'] ?? 1) < 1 && ($a[$k]['scoreDisplayMode'] ?? '') === 'binary')))];
}

function diag_key(): string { $c = store_get('config'); return (string)($c['google_api_key'] ?? ($c['pagespeed_api_key'] ?? '')); }

/** Google Places API (New): datos oficiales de fichas de Google Maps. */
function diag_places(string $q, int $n): array {
    $key = diag_key();
    if ($key === '') throw new RuntimeException('Falta la clave de API de Google (Ajustes del hub → «Google · clave de API»). Sin ella no se pueden leer fichas de Google Maps de forma fiable: márcalo como «No comprobado».');
    $mask = 'places.id,places.displayName,places.formattedAddress,places.nationalPhoneNumber,places.websiteUri,places.rating,places.userRatingCount,places.primaryTypeDisplayName,places.businessStatus,places.googleMapsUri,places.regularOpeningHours.weekdayDescriptions,places.photos.name,places.reviews.rating,places.reviews.publishTime,places.reviews.text.text';
    $ch = curl_init('https://places.googleapis.com/v1/places:searchText');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: ' . $mask],
        CURLOPT_POSTFIELDS => json_encode(['textQuery' => $q, 'languageCode' => 'es', 'regionCode' => 'ES', 'pageSize' => $n])]);
    $j = json_decode((string)curl_exec($ch), true); curl_close($ch);
    if (isset($j['error'])) throw new RuntimeException('Google Places: ' . ($j['error']['message'] ?? 'error'));
    return array_map(function ($p) {
        $rev = $p['reviews'] ?? []; $fechas = array_filter(array_map(fn($r) => substr((string)($r['publishTime'] ?? ''), 0, 10), $rev));
        return ['nombre' => $p['displayName']['text'] ?? '', 'categoria' => $p['primaryTypeDisplayName']['text'] ?? '', 'direccion' => $p['formattedAddress'] ?? '',
            'telefono' => $p['nationalPhoneNumber'] ?? '', 'web' => $p['websiteUri'] ?? '', 'valoracion' => $p['rating'] ?? null, 'n_resenas' => $p['userRatingCount'] ?? 0,
            'estado' => $p['businessStatus'] ?? '', 'horario' => $p['regularOpeningHours']['weekdayDescriptions'] ?? [], 'n_fotos_devueltas' => count($p['photos'] ?? []),
            'resena_mas_reciente_de_las_destacadas' => $fechas ? max($fechas) : '', 'resenas_destacadas' => array_map(fn($r) => ['estrellas' => $r['rating'] ?? null, 'fecha' => substr((string)($r['publishTime'] ?? ''), 0, 10), 'texto' => mb_substr((string)($r['text']['text'] ?? ''), 0, 220)], array_slice($rev, 0, 5)),
            'enlace_maps' => $p['googleMapsUri'] ?? ''];
    }, $j['places'] ?? []);
}

function diag_dom(string $u): string { $h = strtolower((string)parse_url(preg_match('~^https?://~i', $u) ? $u : "https://$u", PHP_URL_HOST)); return preg_replace('/^www\./', '', $h); }
function diag_tel(string $t): string { return substr(preg_replace('/\D/', '', $t), -9); }

function diag_google(array $a): array {
    $q = trim((string)need($a, 'negocio'));
    $web = trim((string)($a['web'] ?? '')); $tel = diag_tel((string)($a['telefono'] ?? ''));
    $R = ['fuente' => 'Google Places API (datos oficiales de Google Maps)', 'fecha' => date('Y-m-d H:i'), 'busqueda' => $q];
    $c = diag_places($q, 5);
    $best = null; $why = '';
    foreach ($c as $p) {
        if ($web !== '' && $p['web'] !== '' && diag_dom($p['web']) === diag_dom($web)) { $best = $p; $why = 'coincide la web'; break; }
        if (strlen($tel) === 9 && diag_tel($p['telefono']) === $tel) { $best = $p; $why = 'coincide el teléfono'; break; }
    }
    if (!$best && $c) { $best = $c[0]; $why = 'PRIMER RESULTADO, sin coincidencia de web ni teléfono: compruébalo antes de usarlo'; }
    $R['ficha'] = $best; $R['seguridad_de_que_es_su_ficha'] = $best ? $why : 'No se ha encontrado ficha en Google Maps';
    $R['otros_resultados'] = array_map(fn($p) => $p['nombre'] . ' · ' . $p['direccion'], array_values(array_filter($c, fn($p) => $p !== $best)));
    if (trim((string)($a['competencia'] ?? '')) !== '') {
        $comp = diag_places(trim((string)$a['competencia']), 8);
        $R['competencia'] = ['busqueda' => $a['competencia'], 'nota' => 'Orden en que Google Maps los devuelve para esa búsqueda',
            'resultados' => array_map(fn($p, $i) => ['posicion' => $i + 1, 'nombre' => $p['nombre'], 'valoracion' => $p['valoracion'], 'n_resenas' => $p['n_resenas'], 'web' => $p['web'], 'direccion' => $p['direccion'],
                'es_el_cliente' => $best && $p['nombre'] === $best['nombre'] && $p['direccion'] === $best['direccion']], $comp, array_keys($comp))];
    }
    $dir = hub_data_dir() . '/diagnosticos'; if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @file_put_contents($dir . '/google-' . preg_replace('/[^a-z0-9]+/i', '_', mb_substr($q, 0, 40)) . '-' . date('Ymd-His') . '.json', json_encode($R, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return $R;
}

function diag_problemas(array $D): array {
    $p = [];
    $add = function (string $g, string $que, string $prueba) use (&$p) { $p[] = ['gravedad' => $g, 'problema' => $que, 'prueba' => $prueba]; };
    if (!$D['respuesta']['carga']) {
        if (!empty($D['respuesta']['bloqueado_para_analisis'])) $add('verificar', 'NO SE PUDO ANALIZAR: el servidor de la web rechazó la comprobación automática. Eso NO significa que la web falle. Ábrela tú y no digas al cliente que no funciona.', $D['respuesta']['error'] ?: 'HTTP ' . $D['respuesta']['status']);
        elseif (($D['respuesta']['status'] ?? 0) === 0 && str_contains($D['respuesta']['error'] ?? '', 'DNS')) $add('alta', 'La web no existe o el dominio no tiene DNS', $D['respuesta']['error']);
        else $add('alta', 'La web da error al abrirla (compruébalo abriéndola tú antes de decírselo al cliente)', $D['respuesta']['error'] ?: 'HTTP ' . $D['respuesta']['status']);
        return $p;
    }
    $h = $D['pagina'] ?? [];
    if (!$D['https']['https_disponible']) $add('alta', 'Sin HTTPS (el navegador la marca como «No segura»)', 'No responde en el puerto 443');
    elseif (empty($D['respuesta']['acaba_en_https'])) $add('alta', 'No redirige a HTTPS', 'URL final: ' . $D['respuesta']['url_final']);
    elseif (isset($D['https']['dias_para_caducar']) && $D['https']['dias_para_caducar'] < 15) $add('media', 'El certificado SSL caduca pronto', 'Caduca el ' . $D['https']['caduca']);
    if (($h['viewport_movil'] ?? '') === '') $add('alta', 'No está adaptada al móvil (sin etiqueta viewport)', 'Falta <meta name="viewport">');
    if (!empty($h['noindex'])) $add('alta', 'La portada está marcada para que Google NO la muestre (noindex)', 'meta robots: ' . $h['meta_robots']);
    if (($h['titulo'] ?? '') === '') $add('alta', 'La portada no tiene título', '<title> vacío');
    elseif (($h['titulo_longitud'] ?? 0) < 20 || ($h['titulo_longitud'] ?? 0) > 70) $add('media', '' . (($h['titulo_longitud'] ?? 0) > 70 ? 'Título de la portada demasiado largo (Google lo corta)' : 'Título de la portada demasiado corto'), '«' . $h['titulo'] . '» (' . $h['titulo_longitud'] . ' caracteres)');
    if (($h['meta_descripcion'] ?? '') === '') $add('media', 'Sin descripción para Google', 'Falta meta description');
    if (empty($h['h1'])) $add('media', 'Sin titular principal (H1)', 'No hay etiqueta H1');
    elseif (count($h['h1']) > 1) $add('baja', 'Varios titulares principales (H1)', count($h['h1']) . ' etiquetas H1');
    if (($h['palabras_visibles'] ?? 0) < 250) $add('media', 'Muy poco texto en la portada', ($h['palabras_visibles'] ?? 0) . ' palabras visibles');
    if (!$D['datos_estructurados']['negocio']) $add('media', 'Sin datos estructurados de negocio (Google y las IA no leen bien nombre, dirección y horario)', 'Tipos JSON-LD: ' . (implode(', ', $D['datos_estructurados']['tipos']) ?: 'ninguno'));
    if (empty($h['telefonos_enlace_tel']) && empty($h['whatsapp'])) $add('media', 'El teléfono no se puede pulsar desde el móvil', 'Sin enlaces tel: ni WhatsApp');
    if (($h['formularios'] ?? 0) === 0) $add('baja', 'Sin formulario de contacto en la portada', '0 formularios');
    if (($h['imagenes'] ?? 0) > 0 && ($h['imagenes_sin_alt'] ?? 0) / max(1, $h['imagenes']) > 0.5) $add('baja', 'Imágenes sin descripción (alt)', $h['imagenes_sin_alt'] . ' de ' . $h['imagenes']);
    if (!empty($h['anio_copyright']) && $h['anio_copyright'] < (int)date('Y') - 1) $add('media', 'Señal de web abandonada: copyright antiguo', '© ' . $h['anio_copyright']);
    if ($D['robots']['existe'] === false) $add('baja', 'Sin robots.txt', 'HTTP ' . ($D['robots']['status'] ?? ''));
    else foreach (['GPTBot', 'OAI-SearchBot', 'PerplexityBot', 'Google-Extended', 'Bingbot'] as $b) if (($D['robots']['bots'][$b] ?? '') === 'BLOQUEADO') $add('alta', "Bloquea a $b en robots.txt (esa IA/buscador no puede leer la web)", 'robots.txt');
    if ($D['sitemap']['existe'] === false) $add('media', 'Sin mapa del sitio (sitemap.xml)', 'No encontrado');
    if ($D['llms_txt'] === false) $add('baja', 'Sin llms.txt (guía para las IA)', '/llms.txt no existe');
    $ps = $D['pagespeed'];
    if (!empty($ps['ok'])) {
        if ($ps['rendimiento'] !== null && $ps['rendimiento'] < 50) $add('alta', 'Muy lenta en móvil', 'PageSpeed rendimiento ' . $ps['rendimiento'] . '/100 · LCP ' . $ps['lcp']);
        elseif ($ps['rendimiento'] !== null && $ps['rendimiento'] < 80) $add('media', 'Lenta en móvil', 'PageSpeed rendimiento ' . $ps['rendimiento'] . '/100 · LCP ' . $ps['lcp']);
    }
    if (!array_filter($D['medicion']['medicion_y_cookies'], fn($s) => str_starts_with($s, 'Google Analytics 4') || str_starts_with($s, 'Google Tag'))) $add('verificar', 'No se ve Google Analytics en el código de la portada (puede cargarse de otra forma: pregúntale si mide sus visitas)', 'Sin etiqueta G- ni GTM en el HTML');
    $orden = ['verificar' => -1, 'alta' => 0, 'media' => 1, 'baja' => 2];
    usort($p, fn($a, $b) => $orden[$a['gravedad']] <=> $orden[$b['gravedad']]);
    return $p;
}

function diag_web(string $web, bool $pagespeed): array {
    @set_time_limit(150);
    $url = diag_norm($web);
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $D = ['web' => $web, 'host' => $host, 'fecha' => date('Y-m-d H:i'), 'metodo' => 'Peticiones reales desde el servidor de innovAI en el momento del análisis; nada estimado.'];
    if (gethostbyname($host) === $host) {
        $alt = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
        if (gethostbyname($alt) === $alt) { $D['respuesta'] = ['carga' => false, 'status' => 0, 'error' => 'El dominio no existe o no tiene DNS']; $D['problemas'] = diag_problemas($D); return $D; }
        $host = $alt; $url = 'https://' . $host;
    }
    $r = diag_get('https://' . $host . '/', 20);
    if (!$r['ok'] || $r['status'] >= 400 || $r['status'] === 0) { $r2 = diag_get('http://' . $host . '/', 20); if ($r2['ok'] && $r2['status'] > 0 && $r2['status'] < 400) $r = $r2; }
    if (in_array($r['status'], [401, 403, 406, 429, 503], true)) {   // posible protección anti-robots: reintento como navegador de escritorio
        sleep(2); $r3 = diag_get('https://' . $host . '/', 20, true, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36');
        if ($r3['ok'] && $r3['status'] > 0 && $r3['status'] < 400) $r = $r3;
    }
    $D['respuesta'] = ['carga' => $r['ok'] && $r['status'] > 0 && $r['status'] < 400,
        'bloqueado_para_analisis' => in_array($r['status'], [401, 403, 406, 429, 503], true) || ($r['status'] === 0 && $r['error'] !== ''), 'status' => $r['status'], 'error' => $r['error'], 'url_final' => $r['final_url'],
        'acaba_en_https' => str_starts_with($r['final_url'], 'https://'), 'redirecciones' => $r['redirecciones'], 'tiempo_respuesta_s' => $r['tiempo_s'], 'peso_html_kb' => round(strlen($r['body']) / 1024)];
    $http = diag_get('http://' . $host . '/', 12, false);
    $D['respuesta']['http_redirige_a_https'] = in_array($http['status'], [301, 302, 307, 308], true) && str_starts_with(strtolower($http['headers']['location'] ?? ''), 'https://');
    $D['https'] = diag_ssl(parse_url($r['final_url'] ?: $url, PHP_URL_HOST) ?: $host);
    if (!$D['respuesta']['carga']) { $D['problemas'] = diag_problemas($D + ['pagina' => []]); return $D; }
    $origin = preg_replace('~^(https?://[^/]+).*$~', '$1', $r['final_url']);
    $D['pagina'] = diag_html($r['body'], $r['final_url']);
    $D['datos_estructurados'] = diag_jsonld($r['body']);
    $D['medicion'] = diag_cms($r['body'], $r['headers']);
    $D['robots'] = diag_robots($origin);
    $D['sitemap'] = diag_sitemap($origin, $D['robots']['sitemaps_declarados'] ?? []);
    $l = diag_get($origin . '/llms.txt', 8);
    $D['llms_txt'] = diag_blq($l) ? null : $l['status'] === 200 && stripos($l['headers']['content-type'] ?? '', 'html') === false && strlen(trim($l['body'])) > 20;
    $D['archivo_historico'] = diag_wayback($host);
    $D['pagespeed'] = $pagespeed ? diag_pagespeed($r['final_url']) : ['ok' => false, 'error' => 'no pedido'];
    $D['problemas'] = diag_problemas($D);
    $dir = hub_data_dir() . '/diagnosticos'; if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @file_put_contents($dir . '/' . preg_replace('/[^a-z0-9.-]/', '_', $host) . '-' . date('Ymd-His') . '.json', json_encode($D, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return $D;
}

tool('diagnostico_web', 'Diagnóstico técnico OBJETIVO de la web de un posible cliente, hecho en el momento desde el servidor de innovAI (solo lectura): si carga, HTTPS y certificado, redirecciones, adaptación a móvil, título, descripción, H1, texto, teléfonos/WhatsApp/emails/redes enlazadas, datos estructurados de negocio, plataforma (WordPress, Wix…), Analytics y cookies, robots.txt con el estado de cada bot de IA, sitemap y n.º de URLs, llms.txt, antigüedad según web.archive.org, PageSpeed Insights móvil (rendimiento, SEO, accesibilidad, LCP) y una lista de problemas con su prueba. Úsalo SIEMPRE antes de opinar sobre la web de un cliente: sus datos son los fiables.', [
    'web' => ['string', 'Dominio o URL de la web (p. ej. protege-t.es)', true],
    'pagespeed' => ['boolean', 'Incluir PageSpeed Insights móvil (tarda 20-60 s). Por defecto sí'],
], fn($a) => diag_web((string)need($a, 'web'), ($a['pagespeed'] ?? true) !== false));

tool('diagnostico_google', 'Ficha de Google Maps (Google Business) de un posible cliente y su competencia, leída de la API oficial de Google Places (solo lectura): valoración, n.º de reseñas, categoría, dirección, teléfono, web, horario, estado, reseñas destacadas con fecha; y, si se pide, los negocios que salen en Google Maps para una búsqueda (p. ej. «taller mecánico Ontinyent») en su orden, marcando si está el cliente. Indica si la ficha encontrada es seguro la suya (coincide web o teléfono).', [
    'negocio' => ['string', 'Nombre del negocio + localidad, p. ej. «PROTEGE-T Benigànim»', true],
    'web' => ['string', 'Su web, para confirmar que la ficha es la suya (opcional)'],
    'telefono' => ['string', 'Su teléfono, para confirmar que la ficha es la suya (opcional)'],
    'competencia' => ['string', 'Búsqueda típica de un cliente suyo: servicio + localidad (opcional)'],
], fn($a) => diag_google($a));

tool('diagnostico_instagram', 'Datos públicos OFICIALES de la cuenta de Instagram de un posible cliente (API de Instagram «business discovery», solo lectura): seguidores, n.º de publicaciones, biografía, web y fecha e interacción de sus últimas publicaciones. Solo funciona con cuentas profesionales (empresa o creador); si es personal o no existe, lo dice.', [
    'usuario' => ['string', 'Usuario de Instagram, sin @ (p. ej. protegetsenalizacion) o URL del perfil', true],
], function ($a) {
    $u = trim((string)need($a, 'usuario'));
    if (preg_match('~instagram\.com/([^/?#]+)~i', $u, $m)) $u = $m[1];
    $u = ltrim($u, '@');
    if (!preg_match('/^[A-Za-z0-9._]{1,30}$/', $u)) throw new InvalidArgumentException("Usuario no válido: $u");
    try {
        $r = meta_g('GET', ig_id(), ['fields' => "business_discovery.username($u){username,name,followers_count,follows_count,media_count,biography,website,media.limit(6){timestamp,media_type,like_count,comments_count,permalink}}"]);
    } catch (Throwable $e) {
        return ['usuario' => $u, 'encontrada' => false, 'motivo' => 'Instagram no la devuelve: no existe, es una cuenta personal o está restringida. NO digas al cliente que no tiene Instagram sin mirarlo tú.', 'detalle' => mb_substr($e->getMessage(), 0, 200)];
    }
    $b = $r['business_discovery'] ?? [];
    $med = $b['media']['data'] ?? [];
    return ['fuente' => 'API oficial de Instagram (business discovery)', 'fecha' => date('Y-m-d H:i'), 'usuario' => $b['username'] ?? $u, 'encontrada' => true,
        'nombre' => $b['name'] ?? '', 'seguidores' => $b['followers_count'] ?? null, 'siguiendo' => $b['follows_count'] ?? null, 'publicaciones' => $b['media_count'] ?? null,
        'biografia' => $b['biography'] ?? '', 'web' => $b['website'] ?? '',
        'ultima_publicacion' => $med ? substr((string)$med[0]['timestamp'], 0, 10) : null,
        'dias_desde_ultima' => $med ? (int)floor((time() - strtotime((string)$med[0]['timestamp'])) / 86400) : null,
        'ultimas' => array_map(fn($m) => ['fecha' => substr((string)$m['timestamp'], 0, 10), 'tipo' => $m['media_type'] ?? '', 'me_gusta' => $m['like_count'] ?? null, 'comentarios' => $m['comments_count'] ?? null, 'enlace' => $m['permalink'] ?? ''], $med)];
});
