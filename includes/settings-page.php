<?php
if (!defined('ABSPATH')) exit;

function ghps_admin_menu() {
    add_menu_page('GitHub Plugin Sync', 'Sync plug', 'manage_options', 'github-plugin-sync', 'ghps_render_settings_page', 'dashicons-update', 80);
}
add_action('admin_menu', 'ghps_admin_menu');

/* -------------------------------------------------------------------------
 * Ukladanie nastavení
 * ---------------------------------------------------------------------- */
function ghps_handle_save_settings() {
    if (!current_user_can('manage_options')) wp_die('Nemáš oprávnenie.');
    check_admin_referer('ghps_save_settings');

    $settings = ghps_get_settings();
    $existing_by_key = [];
    foreach ($settings['repos'] as $r) {
        $existing_by_key[$r['repo'] . '|' . $r['branch'] . '|' . $r['slug']] = $r;
    }

    $repos = [];
    $raw = isset($_POST['ghps_repos']) && is_array($_POST['ghps_repos']) ? $_POST['ghps_repos'] : [];
    foreach ($raw as $row) {
        $repo_name = isset($row['repo']) ? sanitize_text_field($row['repo']) : '';
        if ($repo_name === '') continue; // prázdny riadok (šablóna pre pridávanie) sa preskočí

        $branch = isset($row['branch']) && $row['branch'] !== '' ? sanitize_text_field($row['branch']) : 'main';
        $path = isset($row['path']) ? sanitize_text_field($row['path']) : '';
        $slug = isset($row['slug']) && $row['slug'] !== ''
            ? sanitize_title($row['slug'])
            : sanitize_title(preg_replace('#^.*/#', '', $repo_name));

        // sanitize_key() zmení text na malé písmená – ID generujeme rovno v tomto
        // tvare, aby sa neskôr pri porovnávaní (napr. v manuálnom syncu) nikdy
        // nerozišlo od hodnoty, ktorá prejde cez sanitize_key() z URL parametra.
        $id = isset($row['id']) && $row['id'] !== '' ? sanitize_key($row['id']) : sanitize_key(wp_generate_password(12, false));

        $entry = [
            'id' => $id,
            'repo' => $repo_name,
            'branch' => $branch,
            'path' => $path,
            'slug' => $slug,
            'activate' => !empty($row['activate']),
        ];

        // Zachovaj históriu posledného syncu, ak riadok už existoval.
        foreach ($settings['repos'] as $old) {
            if (sanitize_key($old['id']) === $id) {
                $entry['last_sync'] = $old['last_sync'] ?? '';
                $entry['last_result'] = $old['last_result'] ?? '';
                $entry['last_message'] = $old['last_message'] ?? '';
                $entry['last_commit'] = $old['last_commit'] ?? '';
                $entry['last_version'] = $old['last_version'] ?? '';
                break;
            }
        }

        $repos[] = $entry;
    }

    $settings['repos'] = $repos;
    update_option(GHPS_OPTION, $settings);

    wp_safe_redirect(add_query_arg(['page' => 'github-plugin-sync', 'ghps_notice' => 'saved'], admin_url('admin.php')));
    exit;
}
add_action('admin_post_ghps_save_settings', 'ghps_handle_save_settings');

function ghps_handle_regenerate_secret() {
    if (!current_user_can('manage_options')) wp_die('Nemáš oprávnenie.');
    check_admin_referer('ghps_regenerate_secret');

    $settings = ghps_get_settings();
    $settings['secret'] = wp_generate_password(40, false);
    update_option(GHPS_OPTION, $settings);

    wp_safe_redirect(add_query_arg(['page' => 'github-plugin-sync', 'ghps_notice' => 'secret'], admin_url('admin.php')));
    exit;
}
add_action('admin_post_ghps_regenerate_secret', 'ghps_handle_regenerate_secret');

function ghps_handle_manual_sync() {
    if (!current_user_can('manage_options')) wp_die('Nemáš oprávnenie.');
    check_admin_referer('ghps_manual_sync');

    $repo_id = isset($_GET['repo_id']) ? sanitize_key($_GET['repo_id']) : '';
    $settings = ghps_get_settings();
    $found = null;
    foreach ($settings['repos'] as $r) {
        // sanitize_key() na oboch stranách – ošetruje aj staršie záznamy, ktorých
        // ID bolo uložené ešte pred normalizáciou na malé písmená.
        if (sanitize_key($r['id']) === $repo_id) { $found = $r; break; }
    }

    $notice = 'synced';
    if ($found) {
        $result = ghps_sync_repo($found);
        if (is_wp_error($result)) $notice = 'sync_error';
    } else {
        $notice = 'sync_error';
    }

    wp_safe_redirect(add_query_arg(['page' => 'github-plugin-sync', 'ghps_notice' => $notice], admin_url('admin.php')));
    exit;
}
add_action('admin_post_ghps_manual_sync', 'ghps_handle_manual_sync');

/* -------------------------------------------------------------------------
 * Vykreslenie stránky nastavení
 * ---------------------------------------------------------------------- */
function ghps_render_settings_page() {
    if (!current_user_can('manage_options')) return;
    $settings = ghps_get_settings();
    $repos = $settings['repos'];
    $notice = isset($_GET['ghps_notice']) ? sanitize_key($_GET['ghps_notice']) : '';
    ?>
    <div class="wrap">
        <h1>GitHub Plugin Sync</h1>

        <?php if ($notice === 'saved'): ?><div class="notice notice-success is-dismissible"><p>Nastavenia uložené.</p></div><?php endif; ?>
        <?php if ($notice === 'secret'): ?><div class="notice notice-success is-dismissible"><p>Webhook secret bol vygenerovaný nanovo – nezabudni ho aktualizovať aj v nastaveniach GitHub webhooku.</p></div><?php endif; ?>
        <?php if ($notice === 'synced'): ?><div class="notice notice-success is-dismissible"><p>Synchronizácia prebehla.</p></div><?php endif; ?>
        <?php if ($notice === 'sync_error'): ?><div class="notice notice-error is-dismissible"><p>Synchronizácia zlyhala – pozri stĺpec „Stav“ pri repozitári.</p></div><?php endif; ?>

        <h2>Sledované repozitáre</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('ghps_save_settings'); ?>
            <input type="hidden" name="action" value="ghps_save_settings">

            <table class="widefat" id="ghps-repo-table">
                <thead>
                    <tr>
                        <th>Repozitár</th>
                        <th>Verzia pluginu</th>
                        <th>Posledný sync</th>
                        <th></th>
                    </tr>
                </thead>
                <?php foreach ($repos as $i => $repo): ?>
                    <?php ghps_render_repo_row($repo, $i); ?>
                <?php endforeach; ?>
            </table>

            <p><button type="button" id="ghps-add-row" class="button">+ Pridať repozitár</button></p>
        </form>

        <h2>Webhook</h2>
        <div class="ghps-wh">
            <div class="ghps-wh-row">
                <label class="ghps-wh-label" for="ghps-wh-url">Webhook URL</label>
                <input type="text" id="ghps-wh-url" readonly value="<?php echo esc_attr(ghps_webhook_url()); ?>" onclick="this.select()">
                <button type="button" class="button ghps-copy" data-copy="ghps-wh-url" title="Kopírovať" aria-label="Kopírovať"><span class="dashicons dashicons-admin-page"></span></button>
            </div>
            <div class="ghps-wh-row">
                <label class="ghps-wh-label" for="ghps-wh-secret">Secret</label>
                <input type="text" id="ghps-wh-secret" readonly value="<?php echo esc_attr($settings['secret']); ?>" onclick="this.select()">
                <button type="button" class="button ghps-copy" data-copy="ghps-wh-secret" title="Kopírovať" aria-label="Kopírovať"><span class="dashicons dashicons-admin-page"></span></button>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('ghps_regenerate_secret'); ?>
                    <input type="hidden" name="action" value="ghps_regenerate_secret">
                    <button type="submit" class="button ghps-regen" title="Vygenerovať nový secret" aria-label="Vygenerovať nový secret" onclick="return confirm('Vygenerovať nový secret? Starý prestane fungovať, treba ho zmeniť aj v GitHub webhooku.');"><span class="dashicons dashicons-randomize"></span></button>
                </form>
            </div>
            <p class="ghps-wh-help">
                V GitHub repozitári: <strong>Settings → Webhooks → Add webhook</strong>. Payload URL a Secret skopíruj odtiaľto,
                Content type <code>application/json</code>, udalosti len <strong>Just the push event</strong>.
            </p>
        </div>
        <style>
            .ghps-wh { background: #fff; border: 1px solid #c3c4c7; padding: 4px 12px 10px; max-width: 760px; }
            .ghps-wh-row { display: flex; align-items: center; gap: 6px; padding: 8px 0; border-bottom: 1px solid #f0f0f1; }
            .ghps-wh-row form { margin: 0; display: flex; }
            .ghps-wh-label { flex: 0 0 100px; font-weight: 600; color: #1d2327; }
            .ghps-wh-row input[type=text] { flex: 1 1 auto; min-width: 0; box-sizing: border-box; margin: 0; height: 30px; min-height: 30px; padding: 0 8px; font-size: 13px; font-family: Menlo, Consolas, monospace; color: #50575e; background: #f6f7f7; border-color: #dcdcde; }
            .ghps-wh-row input[type=text]:focus { border-color: #50575e !important; box-shadow: 0 0 0 1px #50575e !important; outline: none !important; }
            .ghps-wh .button.ghps-copy, .ghps-wh .button.ghps-regen {
                width: 36px; height: 30px; min-height: 30px; padding: 0; flex: 0 0 auto;
                display: inline-flex; align-items: center; justify-content: center;
                color: #50575e !important; border-color: #c3c4c7 !important; background: #f6f7f7 !important; box-shadow: none !important;
            }
            .ghps-wh .button.ghps-copy:hover, .ghps-wh .button.ghps-regen:hover,
            .ghps-wh .button.ghps-copy:focus, .ghps-wh .button.ghps-regen:focus { color: #1d2327 !important; border-color: #8c8f94 !important; background: #f0f0f1 !important; }
            .ghps-wh .button .dashicons { color: inherit !important; margin: 0; width: 18px; height: 18px; font-size: 18px; line-height: 18px; }
            .ghps-wh .ghps-copy.is-copied { color: #00a32a !important; }
            .ghps-wh-help { margin: 8px 0 0; font-size: 12px; color: #646970; }
            .ghps-wh-help code { font-size: 11px; background: #f0f0f1; padding: 1px 4px; }
        </style>
        <script>
        document.querySelectorAll('.ghps-copy').forEach(function(btn){
            btn.addEventListener('click', function(){
                var input = document.getElementById(btn.getAttribute('data-copy'));
                if (!input) return;
                var done = function(){
                    var icon = btn.querySelector('.dashicons');
                    btn.classList.add('is-copied'); icon.className = 'dashicons dashicons-yes';
                    setTimeout(function(){ btn.classList.remove('is-copied'); icon.className = 'dashicons dashicons-admin-page'; }, 1500);
                };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(done, function(){ input.select(); document.execCommand('copy'); done(); });
                } else { input.select(); document.execCommand('copy'); done(); }
            });
        });
        </script>

        <template id="ghps-row-template">
            <?php ghps_render_repo_row(['id' => '', 'repo' => '', 'branch' => 'main', 'path' => '', 'slug' => '', 'activate' => true], '__INDEX__', true); ?>
        </template>
    </div>
    <style>
        #ghps-repo-table [hidden] { display: none !important; }
        #ghps-repo-table > tbody.ghps-repo > tr > td { vertical-align: middle; }
        #ghps-repo-table > tbody.ghps-repo + tbody.ghps-repo > tr.ghps-view > td { border-top: 1px solid #dcdcde; }
        #ghps-repo-table .ghps-ok, #ghps-repo-table .ghps-err { width: 20px; height: 20px; font-size: 20px; vertical-align: -5px; margin-right: 2px; }
        #ghps-repo-table .ghps-ok { color: #00a32a; }
        #ghps-repo-table .ghps-err { color: #d63638; }
        #ghps-repo-table .ghps-name { font-weight: 600; font-size: 14px; }
        #ghps-repo-table .ghps-actions { text-align: right; white-space: nowrap; }
        #ghps-repo-table .ghps-actions .button {
            margin-left: 4px; width: 36px; height: 32px; min-height: 32px; padding: 0;
            display: inline-flex; align-items: center; justify-content: center; vertical-align: middle;
            color: #50575e !important; border-color: #c3c4c7 !important; background: #f6f7f7 !important; box-shadow: none !important;
        }
        #ghps-repo-table .ghps-actions .button:hover,
        #ghps-repo-table .ghps-actions .button:focus { color: #1d2327 !important; border-color: #8c8f94 !important; background: #f0f0f1 !important; }
        #ghps-repo-table .ghps-actions .dashicons { color: inherit !important; margin: 0; width: 20px; height: 20px; font-size: 20px; line-height: 20px; }
        #ghps-repo-table tr.ghps-edit > td { background: #f6f7f7; padding: 10px 12px 12px; border-top: 1px solid #dcdcde; }
        #ghps-repo-table .ghps-fields { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 8px 10px; }
        #ghps-repo-table .ghps-f { display: flex; flex-direction: column; min-width: 0; }
        #ghps-repo-table .ghps-f-repo, #ghps-repo-table .ghps-f-path { flex: 2 1 170px; }
        #ghps-repo-table .ghps-f-slug { flex: 1.5 1 140px; }
        #ghps-repo-table .ghps-f-branch { flex: 0 1 90px; }
        #ghps-repo-table .ghps-f label { font-size: 11px; color: #646970; margin: 0 0 2px; line-height: 1.4; }
        #ghps-repo-table .ghps-f input[type=text] { box-sizing: border-box; width: 100%; margin: 0; min-height: 30px; height: 30px; padding: 0 8px; font-size: 13px; line-height: 28px; }
        #ghps-repo-table .ghps-f input[type=text]:focus { border-color: #50575e !important; box-shadow: 0 0 0 1px #50575e !important; outline: none !important; }
        #ghps-repo-table .ghps-f-check input:focus { border-color: #50575e !important; box-shadow: 0 0 0 1px #50575e !important; outline: none !important; }
        #ghps-repo-table .ghps-f-check { flex: 0 0 auto; height: 30px; display: flex; align-items: center; }
        #ghps-repo-table .ghps-f-check label { font-size: 13px; color: #1d2327; white-space: nowrap; }
        #ghps-repo-table .ghps-f-check input { margin: 0 4px 0 0; }
        #ghps-repo-table .ghps-edit-buttons { flex: 0 0 100%; display: flex; gap: 6px; margin-top: 2px; }
        #ghps-repo-table .ghps-edit-buttons .button { min-height: 30px; height: 30px; line-height: 28px; }
    </style>
    <script>
    (function(){
        var table = document.getElementById('ghps-repo-table');
        var template = document.getElementById('ghps-row-template');
        var addBtn = document.getElementById('ghps-add-row');
        var counter = <?php echo (int) count($repos); ?>;

        function setEditing(group, on) {
            group.classList.toggle('is-editing', on);
            group.querySelector('tr.ghps-edit').hidden = !on;
            var b = group.querySelector('.ghps-edit-row');
            if (b) b.hidden = on;
            var r = group.querySelector('.ghps-remove-row');
            if (r) r.hidden = !on;
        }

        // Pôvodné hodnoty polí – „Zrušiť“ ich vráti späť.
        function remember(group) {
            group.querySelectorAll('tr.ghps-edit input').forEach(function(i){
                i.dataset.orig = i.type === 'checkbox' ? (i.checked ? '1' : '') : i.value;
            });
        }
        function restore(group) {
            group.querySelectorAll('tr.ghps-edit input').forEach(function(i){
                if (i.dataset.orig === undefined) return;
                if (i.type === 'checkbox') i.checked = i.dataset.orig === '1'; else i.value = i.dataset.orig;
            });
        }

        addBtn.addEventListener('click', function(){
            var html = template.innerHTML.replace(/__INDEX__/g, counter++);
            var wrapper = document.createElement('table');
            wrapper.innerHTML = html;
            var group = wrapper.querySelector('tbody');
            table.appendChild(group);
            var first = group.querySelector('input[name$="[repo]"]');
            if (first) first.focus();
        });

        // Klik môže trafiť ikonu (span vo vnútri tlačidla), nie samotné
        // tlačidlo – preto hľadáme najbližšie tlačidlo cez closest().
        table.addEventListener('click', function(e){
            var t = e.target && e.target.closest ? e.target : null;
            if (!t) return;
            var group = t.closest('tbody.ghps-repo');
            if (!group) return;

            if (t.closest('.ghps-edit-row')) {
                e.preventDefault();
                remember(group);
                setEditing(group, true);
                var first = group.querySelector('tr.ghps-edit input[type=text]');
                if (first) first.focus();
                return;
            }
            if (t.closest('.ghps-cancel-row')) {
                e.preventDefault();
                if (group.classList.contains('is-new')) { group.remove(); return; }
                restore(group);
                setEditing(group, false);
                return;
            }
            var btn = t.closest('.ghps-remove-row');
            if (btn) {
                e.preventDefault();
                var input = group.querySelector('input[name$="[repo]"]');
                var name = input && input.value ? input.value : 'tento riadok';
                if (!confirm('Odstrániť „' + name + '“ zo sledovaných repozitárov? (Samotný plugin ostane nainštalovaný.)')) return;
                var isNew = group.classList.contains('is-new');
                var form = table.closest('form');
                group.remove();
                // Nový (ešte neuložený) riadok len zmizne, uložený sa hneď odstráni aj z nastavení.
                if (!isNew) form.submit();
            }
        });
    })();
    </script>
    <?php
}

/**
 * Jeden sledovaný repozitár = vlastný <tbody> s dvoma riadkami:
 *  - kompaktný riadok (názov, verzia, posledný sync, tlačidlá Sync a Upraviť),
 *  - riadok s poliami na úpravu – skrytý, kým sa neklikne „Upraviť“.
 * Polia sa odosielajú vždy (aj keď sú skryté), takže ukladanie funguje ako doteraz.
 * Nový repozitár ($editing = true) sa otvorí rovno v úprave.
 */
function ghps_render_repo_row($repo, $index, $editing = false) {
    $sync_admin_url = wp_nonce_url(
        add_query_arg(['action' => 'ghps_manual_sync', 'repo_id' => $repo['id']], admin_url('admin-post.php')),
        'ghps_manual_sync'
    );
    $n = 'ghps_repos[' . $index . ']';
    $fid = 'ghps-' . $index . '-';
    $has_sync = !empty($repo['id']) && !empty($repo['last_sync']);
    ?>
    <tbody class="ghps-repo<?php echo $editing ? ' is-editing is-new' : ''; ?>">
    <tr class="ghps-view">
        <td class="ghps-name"><?php echo $repo['repo'] !== '' ? esc_html($repo['repo']) : '<span class="description">Nový repozitár</span>'; ?></td>
        <td>
            <?php if ($has_sync && !empty($repo['last_version'])): ?>
                <strong>v<?php echo esc_html($repo['last_version']); ?></strong>
            <?php else: ?>
                <span class="description">–</span>
            <?php endif; ?>
        </td>
        <td>
            <?php if ($has_sync): ?>
                <div>
                    <?php if ($repo['last_result'] === 'ok'): ?><span class="dashicons dashicons-yes ghps-ok" title="Synchronizácia prebehla"></span><?php else: ?><span class="dashicons dashicons-warning ghps-err" title="Synchronizácia zlyhala"></span><?php endif; ?>
                    <?php $ts = strtotime((string) $repo['last_sync']); ?>
                    <?php if ($ts): ?>
                        <strong><?php echo esc_html(date('j.n.Y', $ts)); ?></strong> o <?php echo esc_html(date('G:i:s', $ts)); ?>
                    <?php else: ?>
                        <?php echo esc_html($repo['last_sync']); ?>
                    <?php endif; ?>
                </div>
                <?php if (!empty($repo['last_message']) && $repo['last_result'] !== 'ok'): ?>
                    <div style="max-width:420px;color:#a00"><?php echo esc_html($repo['last_message']); ?></div>
                <?php elseif (!empty($repo['last_message']) && $repo['last_message'] !== 'Nainštalované.'): ?>
                    <div style="max-width:420px;color:#555"><?php echo esc_html($repo['last_message']); ?></div>
                <?php endif; ?>
            <?php else: ?>
                <span class="description">zatiaľ nesynchronizované</span>
            <?php endif; ?>
        </td>
        <td class="ghps-actions">
            <?php if (!empty($repo['id'])): ?>
                <a class="button" href="<?php echo esc_url($sync_admin_url); ?>" title="Synchronizovať teraz" aria-label="Synchronizovať teraz"><span class="dashicons dashicons-update"></span></a>
            <?php endif; ?>
            <button type="button" class="button ghps-edit-row" title="Upraviť" aria-label="Upraviť"<?php echo $editing ? ' hidden' : ''; ?>><span class="dashicons dashicons-edit"></span></button>
            <button type="button" class="button ghps-remove-row" title="Odstrániť" aria-label="Odstrániť"<?php echo $editing ? '' : ' hidden'; ?>><span class="dashicons dashicons-trash"></span></button>
        </td>
    </tr>
    <tr class="ghps-edit"<?php echo $editing ? '' : ' hidden'; ?>>
        <td colspan="4">
            <div class="ghps-fields">
                <div class="ghps-f ghps-f-repo">
                    <label for="<?php echo esc_attr($fid); ?>repo">Repozitár</label>
                    <input type="text" id="<?php echo esc_attr($fid); ?>repo" name="<?php echo esc_attr($n); ?>[repo]" value="<?php echo esc_attr($repo['repo']); ?>" placeholder="owner/repo">
                </div>
                <div class="ghps-f ghps-f-branch">
                    <label for="<?php echo esc_attr($fid); ?>branch">Vetva</label>
                    <input type="text" id="<?php echo esc_attr($fid); ?>branch" name="<?php echo esc_attr($n); ?>[branch]" value="<?php echo esc_attr($repo['branch'] ?: 'main'); ?>" placeholder="main">
                </div>
                <div class="ghps-f ghps-f-path">
                    <label for="<?php echo esc_attr($fid); ?>path">Cesta k pluginu</label>
                    <input type="text" id="<?php echo esc_attr($fid); ?>path" name="<?php echo esc_attr($n); ?>[path]" value="<?php echo esc_attr($repo['path'] ?? ''); ?>" placeholder="prázdne = koreň repa">
                </div>
                <div class="ghps-f ghps-f-slug">
                    <label for="<?php echo esc_attr($fid); ?>slug">Priečinok (slug)</label>
                    <input type="text" id="<?php echo esc_attr($fid); ?>slug" name="<?php echo esc_attr($n); ?>[slug]" value="<?php echo esc_attr($repo['slug']); ?>" placeholder="napr. nox-art-festival">
                </div>
                <div class="ghps-f-check">
                    <label title="Po prvej inštalácii plugin rovno zapne"><input type="checkbox" name="<?php echo esc_attr($n); ?>[activate]" <?php checked(!empty($repo['activate'])); ?>>Auto-aktivovať</label>
                </div>
                <div class="ghps-edit-buttons">
                    <button type="submit" class="button button-primary">Uložiť</button>
                    <button type="button" class="button ghps-cancel-row">Zrušiť</button>
                </div>
            </div>
            <input type="hidden" name="<?php echo esc_attr($n); ?>[id]" value="<?php echo esc_attr($repo['id']); ?>">
        </td>
    </tr>
    </tbody>
    <?php
}
