<?php
/**
 * BPLO Portal — Shared Enterprise Admin Shell (Bottom)
 * Owner: Developer 3 (Dave)
 *
 * Optional variable from caller:
 *   - string $extraScripts  Optional inline or external <script> tags
 */

declare(strict_types=1);
?>
      </main>
    </div>
  </div>

  <script src="<?= e(ASSETS_URL) ?>/js/app.js"></script>
  <script>
    (function () {
      var toggle = document.getElementById('bploSidebarToggle');
      var sidebar = document.getElementById('bploSidebar');
      if (toggle && sidebar) {
        toggle.addEventListener('click', function () {
          var isOpen = sidebar.classList.toggle('is-open');
          toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
      }
    })();
  </script>
  <?php if (!empty($extraScripts)): ?>
    <?= $extraScripts ?>
  <?php endif; ?>
</body>
</html>
