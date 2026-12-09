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
      if (!toggle || !sidebar) { return; }

      // Backdrop behind the open sidebar (mobile only; styled in bplo.css)
      var backdrop = document.createElement('div');
      backdrop.className = 'bplo-sidebar-backdrop';
      document.body.appendChild(backdrop);

      function setOpen(open) {
        sidebar.classList.toggle('is-open', open);
        backdrop.classList.toggle('is-visible', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      }

      toggle.addEventListener('click', function () {
        setOpen(!sidebar.classList.contains('is-open'));
      });

      backdrop.addEventListener('click', function () { setOpen(false); });

      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && sidebar.classList.contains('is-open')) {
          setOpen(false);
          toggle.focus();
        }
      });

      window.addEventListener('resize', function () {
        if (window.innerWidth > 900 && sidebar.classList.contains('is-open')) {
          setOpen(false);
        }
      });
    })();
  </script>
  <?php if (!empty($extraScripts)): ?>
    <?= $extraScripts ?>
  <?php endif; ?>
</body>
</html>