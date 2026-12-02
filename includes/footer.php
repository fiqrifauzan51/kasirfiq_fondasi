    </div><!-- /.page-body -->
  </div><!-- /.main-content -->
</div><!-- /.app-layout -->

<div class="toast" id="globalToast"></div>
<script>
let __toastTimeout;
function showToast(msg) {
  const el = document.getElementById('globalToast');
  if (!el) return;
  el.textContent = msg;
  el.classList.add('show');
  clearTimeout(__toastTimeout);
  __toastTimeout = setTimeout(() => el.classList.remove('show'), 2800);
}
</script>
