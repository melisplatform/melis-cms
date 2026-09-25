<?php

namespace MelisCms\PageEditor\Controller;

use Laminas\Http\PhpEnvironment\Response as HttpResponse;
use MelisCore\Controller\MelisAbstractActionController;
use MelisCms\PageEditor\PageContentProvider;

/**
 * EditionRenderPageController — the "clean edit render" (Phase 2, path C).
 *
 * Returns the FULL page (template + plugins + site CSS/JS) rendered by the front pipeline in
 * melis mode — so it is visually faithful and its blocks carry the addressable markers
 * (`data-plugin-id`, `data-dnd-id`) — but with the LEGACY EDIT JS REMOVED (MelisCms dragndrop /
 * jquery-ui / sortable / tinymce) and the legacy edit chrome hidden. On this JS-free, marked,
 * styled canvas the React editor can own ALL interaction (drag, menus, palette) without fighting
 * the legacy editor.
 *
 * The render is produced by an internal, authenticated request to the same URL the legacy edition
 * uses (`/id/<idPage>/renderMode/melis?melisSite=<ns>`), forwarding the caller's session cookies,
 * then post-processed. No legacy file is modified; nothing runs the legacy edit JS here.
 *
 * Route: GET /melis/react-api/cms-page/edition/render?idPage=X   → text/html
 */
class EditionRenderPageController extends MelisAbstractActionController
{
    use ReactApiPageGuardTrait;

    private const MELIS_KEY = 'meliscms_page';

    public function pageAction(): HttpResponse
    {
        /** @var HttpResponse $response */
        $response = $this->getResponse();

        // Guard (returns JSON on failure — fine, it's an error path).
        if ($deny = $this->denyUnlessAccess()) {
            return $deny;
        }

        try {
            $idPage = (int) $this->params()->fromQuery('idPage', 0);
            if ($idPage <= 0) {
                return $this->html($response, 400, '<!doctype html><meta charset=utf-8><p>idPage is required');
            }

            $ns = (new PageContentProvider($this->getServiceManager()))->siteNamespace($idPage);
            if ($ns === '') {
                return $this->html($response, 404, '<!doctype html><meta charset=utf-8><p>template/site not found for this page');
            }

            // The canvas shows the WORKING edit session: renderMode=melis reads
            // $_SESSION['meliscms']['content-pages'][idPage] in priority, which is exactly where the
            // React editor writes its edits (SessionContentStore) — so reorder/resize/add/remove/tag
            // edits show live. When the session is empty (page never edited) the plugins fall back to
            // the DB draft, so a fresh open renders the current saved/published content unchanged.
            [$html, $innerCode] = $this->fetchMelisRender($idPage, $ns);
            if ($html === null) {
                return $this->html($response, 502, '<!doctype html><meta charset=utf-8><p>internal render failed (inner HTTP ' . $innerCode . ')');
            }

            // Device preview: the canvas passes vw=375 (mobile) / 768 (tablet) / 0 (desktop). We bake a
            // fixed-width viewport meta so the page lays out at THAT width regardless of how the browser
            // resolves an iframe's viewport (changing it client-side after load doesn't relayout, and a
            // meta-less iframe isn't reliably element-width across engines) → deterministic reflow.
            $vw = (int) $this->params()->fromQuery('vw', 0);
            return $this->html($response, 200, $this->stripLegacyEdit($html, $vw));
        } catch (\Throwable $e) {
            return $this->html($response, 500, '<!doctype html><meta charset=utf-8><p>render error: ' . htmlspecialchars($e->getMessage()));
        }
    }

    private function html(HttpResponse $response, int $status, string $body): HttpResponse
    {
        $response->setStatusCode($status);
        $response->getHeaders()
            ->addHeaderLine('Content-Type', 'text/html; charset=utf-8')
            ->addHeaderLine('Cache-Control', 'no-store, no-cache, must-revalidate');
        $response->setContent($body);
        return $response;
    }

    /**
     * Internal authenticated render of the melis-mode page, via the front pipeline, forwarding the
     * caller's cookies + Host so the site resolves and the BO session is honoured.
     */
    private function fetchMelisRender(int $idPage, string $ns): array
    {
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $cookie = $_SERVER['HTTP_COOKIE'] ?? '';
        $url    = 'http://127.0.0.1/id/' . $idPage . '/renderMode/melis?melisSite=' . rawurlencode($ns);

        // Release the PHP session lock BEFORE the internal sub-request: this request holds the
        // session (opened by the auth guard); the inner render needs the same session and would
        // otherwise block on the lock → deadlock/timeout. We don't touch the session afterwards.
        if (function_exists('session_write_close') && session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Host: ' . $host,
                'Cookie: ' . $cookie,
                'X-Requested-With: XMLHttpRequest',
            ],
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $out  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $ok = ($out !== false && $code === 200 && $out !== '');
        return [$ok ? (string) $out : null, $code];
    }

    /**
     * Remove the MelisCms edit JS (all `/MelisCms/js/*` = dragndrop / jquery-ui / touch-punch /
     * sortable, plus tinymce) so nothing legacy runs on the canvas; hide the legacy edit chrome.
     * The site's own CSS/JS (owl, bootstrap, wow…) and the `data-plugin-id`/`data-dnd-id` markers
     * are kept — the page displays faithfully and React owns interaction.
     */
    private function stripLegacyEdit(string $html, int $vw = 0): string
    {
        // <script src="…/MelisCms/js/…"></script>  and any tinymce script
        $html = (string) preg_replace('#<script\b[^>]*\bsrc="[^"]*/MelisCms/js/[^"]*"[^>]*>\s*</script>#i', '', $html);
        $html = (string) preg_replace('#<script\b[^>]*\bsrc="[^"]*tinymce[^"]*"[^>]*>\s*</script>#i', '', $html);
        // Edit-mode CSS (drag-drop / jquery-ui chrome styling) — display uses the SITE css only. EXCEPT
        // `dynamic-dragndrop.css`: it carries the empty drag-drop ZONE look (pale background + the "+"
        // add-hint icon + placeholder) that must match the LEGACY editor. Keep it so the React canvas'
        // empty zones look identical to Old. The edit chrome it also styles stays hidden by the block
        // injected below.
        $html = (string) preg_replace('#<link\b[^>]*\bhref="[^"]*/MelisCms/css/(?![^"]*dynamic-dragndrop)[^"]*"[^>]*>#i', '', $html);
        // Drop the site's responsive viewport meta, then (for a device preview) bake an explicit
        // fixed-width one. In an iframe `width=device-width` = the SCREEN width, so the page never
        // reflows to the frame; a fixed `width=375`/`768` forces the layout viewport → deterministic
        // reflow at that device width. vw=0 (desktop) → no meta → the iframe follows its element width.
        $html = (string) preg_replace('#<meta\b[^>]*\bname=(["\']?)viewport\1[^>]*>#i', '', $html);
        if ($vw > 0) {
            $meta = '<meta name="viewport" content="width=' . $vw . ', initial-scale=1, shrink-to-fit=no">';
            $html = stripos($html, '</head>') !== false
                ? (string) preg_replace('#</head>#i', $meta . '</head>', $html, 1)
                : $meta . $html;
        }
        // inline scripts that init/refer to the legacy edit machinery (would throw once its JS is gone)
        $html = (string) preg_replace_callback(
            '#<script\b(?![^>]*\bsrc=)[^>]*>(.*?)</script>#is',
            static function (array $m): string {
                return preg_match('#(DragDrop|dragdrop|dragndrop|dynamicDnd|\.sortable\(|melisCms\.|tinymce|initPlugin)#i', $m[1]) ? '' : $m[0];
            },
            $html
        );

        // Re-add the TinyMCE CORE library (stripped above with the rest of the legacy edit JS) as a
        // plain <head> <script> — so the browser fetches it in PARALLEL with the rest of this page,
        // the same way the legacy edition gets it: embedded in its own initial HTML response, not
        // injected afterward. The React canvas's own click-to-edit (EditionCanvas.tsx) otherwise only
        // starts loading it once the WHOLE iframe has already finished loading (onFrameLoad) — a
        // guaranteed sequential delay after the page visibly "shows up" instead of an overlapping one,
        // which is exactly why legacy felt instantly editable and the new canvas didn't. Standalone
        // library, no jQuery dependency, so safe this early regardless of where the site's own jQuery
        // script sits. melis_tinymce.js (which DOES need jQuery) still loads later, client-side, once
        // the page is confirmed ready (ensureMelisEnv) — by then this is already cached, so that step
        // is instant too.
        //
        // CSRF emitter too: layoutMelis.phtml loads it through its inline scriptMap loader, which the
        // inline-script strip above removes (it names tinymce/MelisCms). Without it, every back-office
        // POST made from this canvas (e.g. the AI mini-template bridge's createMiniTemplate) goes out
        // with no X-Melis-Csrf header and is refused 403 "token-missing". No jQuery dependency; its
        // own guard makes a second load a no-op. Stamped with the file mtime, as layoutMelis does.
        $csrfFile = dirname((new \ReflectionClass(\MelisCore\Module::class))->getFileName(), 2) . '/public/js/core/melisCsrf.js';
        $inject = '<script src="/MelisCore/js/core/melisCsrf.js?v=' . (is_file($csrfFile) ? filemtime($csrfFile) : '0') . '"></script>'
            . '<script src="/MelisCore/js/library/tinymce/tinymce.min.js"></script>'
            . '<style id="melis-react-clean">'
            . '.melis-plugin-tools-box,.m-plugin-sub-tools,.dnd-plugin-sub-tools,.melis-plugin-title-box,'
            . '.dnd-layout-buttons,.dnd-plugin-title-and-sub-tools,.melis-plugin-indicator,.dnd-layout-indicator,'
            // Legacy floating plugin-menu bar (`#melisPluginBtn` toggle + JS-loaded palette). Styled/
            // positioned by the stripped MelisCms edit CSS/JS, so without them it falls back to a full-width
            // block at the page bottom showing a bare blue `fa-plug` icon. Pure legacy edit chrome — the
            // React editor owns plugin-adding — so hide it. (Not in Old edition/front: front has no chrome,
            // Old keeps the CSS that hides/floats it.)
            . '.melis-cms-dnd-box'
            . '{display:none!important}'
            . '[data-plugin-id][data-dnd-id]{outline:1px dashed rgba(220,38,38,.30);outline-offset:-1px}'
            // WYSIWYG width parity with the FRONT. In melis (edit) mode each block is wrapped in an EXTRA
            // `.melis-ui-outlined` edit-chrome div the front doesn't have, and for tags/mini-templates the
            // `plugin-width-*` class sits on the INNER content wrapper — so the block laid out differently
            // than the published front (a 50% block didn't shrink, siblings didn't wrap below). Make the
            // `.melis-ui-outlined` itself the float box that CARRIES the width (its plugin-width class is
            // already present for module plugins, and copied up from the tools-box data-attrs client-side
            // for tags — see onFrameLoad), and force every inner `[data-melis-plugin-tag-id]` wrapper to
            // fill it (100%, no double float). Result: a 50% block is 50% and wide siblings wrap below,
            // exactly like the front. Scoped to blocks inside a drag-drop column so hardcoded header/footer
            // plugins are untouched. Width VALUES come from the loaded plugin-width.min.css.
            . '[class^="plugin-width"]{margin:0}'
            . '.dnd-plugins-row > div[class*="dnd-plugins-col-"] > .melis-ui-outlined{float:left;box-sizing:border-box;max-width:100%}'
            . '.dnd-plugins-row > div[class*="dnd-plugins-col-"] > .melis-ui-outlined:not([class*="plugin-width"]){width:100%}'
            . '.melis-ui-outlined [data-melis-plugin-tag-id]{width:100%!important;float:none!important;margin:0!important;max-width:100%!important}'
            // Reorder arrows (client-injected `.melis-react-move`): show ONLY for the hovered/selected
            // plugin, otherwise adjacent short/tight blocks stack their bars and overlap. Injected here
            // (server render is no-store) with !important so it applies even against a stale cached brick.js
            // (max-age 86400, no ETag) that still forces the bars visible — no brick rebuild needed to fix it.
            . '.melis-react-move{opacity:0!important;pointer-events:none!important;transition:opacity .12s}'
            . '.melis-react-has-cfg:hover>.melis-react-move,.melis-react-sel>.melis-react-move{opacity:1!important;pointer-events:auto!important}'
            // Column gutter parity with the FRONT. Inside a split zone the `.dnd-layout-wrapper` (legacy edit
            // chrome, present only in melis mode) carries `margin:0 .5rem` — an extra 8px each side ON TOP of
            // the bootstrap column padding (12px). So two adjacent columns showed a 40px gap where the
            // published front (no wrapper) has the plain 24px bootstrap gutter. Zero the wrapper's horizontal
            // margin inside the layout columns so the canvas gap matches the front. Scoped to `.dnd-plugins-row`
            // (only exists for multi-column layouts), so single full-width zones are untouched.
            . '.dnd-plugins-row .dnd-layout-wrapper{margin-left:0!important;margin-right:0!important}'
            // Drag-drop COLUMNS equal height. dynamic-dragndrop.css sets the row `align-items:center`, so a
            // short/empty column floats mid-height next to a tall one instead of matching it. Stretch the row
            // and let each cell fill its (now-stretched) column → every column of a split zone ends at the
            // tallest column's height. Scoped to the layout columns.
            . '.dnd-plugins-row{align-items:stretch!important}'
            . '.dnd-plugins-row>[class*="col-"]{display:flex;flex-direction:column}'
            . '.dnd-plugins-row>[class*="col-"]>.melis-dragdropzone-container{flex:1 1 auto;min-height:0;display:flex;flex-direction:column}'
            . '.dnd-plugins-row>[class*="col-"]>.melis-dragdropzone-container>*{flex:1 1 auto;min-height:0}'
            // …but do NOT distribute STACKED sub-zones. In layouts like "1 col left + 3 cols right" the
            // right side is a column holding N nested `.dnd-plugins-row`s stacked vertically. dynamic-
            // dragndrop.css (kept) gives those nested rows `flex:1;height:100%;align-items:center`, so when the
            // OTHER column is very tall (a full hero) each stacked block gets an equal SLICE of that height and
            // floats centered in it → huge vertical holes between blocks. The published front has none of this
            // CSS: the blocks stack at their natural height at the top. So force nested rows back to natural
            // height, top-aligned — the blocks sit together like the front, empty space stays below. Only
            // matches nested rows (a `.dnd-plugins-row` inside a column of a `.dnd-plugins-row`), so the
            // top-level side-by-side equal-height above is untouched.
            . '.dnd-plugins-row>[class*="dnd-plugins-col-"]>.dnd-plugins-row{flex:0 0 auto!important;height:auto!important;align-items:flex-start!important;justify-content:flex-start!important}'
            // Empty-cell placeholder of the "N cols left/right" layouts (0011041). dynamic-dragndrop.css
            // shrinks it for the LEGACY editor's small side cells (min-height 62/100px): label at top:5%
            // (-20% for the 4-cols ones) and a 31×40 icon at 25–30% !important. Here every empty cell is a
            // full drop area, so the label landed on the cell's top border with a tiny icon mid-cell.
            // Restore the default placeholder (the one every other cell uses: icon 40%, label 49%).
            . $this->layoutPlaceholderReset()
            // Doubled dashed frame (0011041): the top-level `.dnd-layout-wrapper` outline (legacy frame
            // around a zone + its layout toolbar, hidden here) runs 8px outside the cell's own dashed
            // border → two dashed lines above and below every single-cell zone. Keep it only where it
            // GROUPS several cells (a real split layout: two columns or two rows).
            . '.melis-dragdropzone-container>.dnd-layout-wrapper:not(:has(.dnd-plugins-row>[class*="dnd-plugins-col-"]~[class*="dnd-plugins-col-"])):not(:has(.dnd-plugins-row~.dnd-plugins-row)){outline:none!important}'
            // Empty-cell placeholder of the "N cols left/right" layouts (0011041). dynamic-dragndrop.css
            // shrinks it for the LEGACY editor's small side cells (min-height 62/100px): label at top:5%
            // (-20% for the 4-cols ones) and a 31×40 icon at 25–30% !important. Here every empty cell is a
            // full drop area, so the label landed on the cell's top border with a tiny icon mid-cell.
            // Restore the default placeholder (the one every other cell uses: icon 40%, label 49%).
            . $this->layoutPlaceholderReset()
            // Doubled dashed frame (0011041): the top-level `.dnd-layout-wrapper` outline (legacy frame
            // around a zone + its layout toolbar, hidden here) runs 8px outside the cell's own dashed
            // border → two dashed lines above and below every single-cell zone. Keep it only where it
            // GROUPS several cells (a real split layout: two columns or two rows).
            . '.melis-dragdropzone-container>.dnd-layout-wrapper:not(:has(.dnd-plugins-row>[class*="dnd-plugins-col-"]~[class*="dnd-plugins-col-"])):not(:has(.dnd-plugins-row~.dnd-plugins-row)){outline:none!important}'
            . '</style>';
        if (stripos($html, '</head>') !== false) {
            return (string) preg_replace('#</head>#i', $inject . '</head>', $html, 1);
        }
        return $inject . $html;
    }

    /**
     * Canvas CSS putting the empty-cell placeholder of the "N cols left/right" layouts back to the
     * default one (see stripLegacyEdit, 0011041). One more class than dynamic-dragndrop.css's rules,
     * so these win over its `!important` tops.
     */
    private function layoutPlaceholderReset(): string
    {
        $layouts = [
            'dnd-3-cols-1-col-left-w-2-cols-right',
            'dnd-3-cols-2-cols-left-w-1-col-right',
            'dnd-4-cols-1-col-left-w-3-cols-right',
            'dnd-4-cols-3-cols-left-w-1-col-right',
        ];
        $sel = static fn (string $pseudo): string => implode(',', array_map(
            static fn (string $l): string => ".$l .melis-dragdropzone.no-content::$pseudo",
            $layouts
        ));

        return $sel('before') . '{top:49%!important}'
            . $sel('after') . '{top:40%!important;width:200px!important;height:100px!important;font-size:50px!important}';
    }

    /**
     * Canvas CSS putting the empty-cell placeholder of the "N cols left/right" layouts back to the
     * default one (see stripLegacyEdit, 0011041). One more class than dynamic-dragndrop.css's rules,
     * so these win over its `!important` tops.
     */
    private function layoutPlaceholderReset(): string
    {
        $layouts = [
            'dnd-3-cols-1-col-left-w-2-cols-right',
            'dnd-3-cols-2-cols-left-w-1-col-right',
            'dnd-4-cols-1-col-left-w-3-cols-right',
            'dnd-4-cols-3-cols-left-w-1-col-right',
        ];
        $sel = static fn (string $pseudo): string => implode(',', array_map(
            static fn (string $l): string => ".$l .melis-dragdropzone.no-content::$pseudo",
            $layouts
        ));

        return $sel('before') . '{top:49%!important}'
            . $sel('after') . '{top:40%!important;width:200px!important;height:100px!important;font-size:50px!important}';
    }
}
