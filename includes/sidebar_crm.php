<?php
/**
 * The Sales & CRM portal's sidebar, worn by Customer Relations on every page
 * and by an administrator who has stepped into the portal.
 *
 * The menu itself lives in modules/crm/_shell.php (crmSidebar). What stays
 * here is what rides along with it: the live counts, and the walk-in quick
 * capture, which is how a lead standing in the showroom gets into the system
 * in ten seconds rather than after they have left.
 */
require_once __DIR__ . '/../modules/crm/_shell.php';
crmSidebar();
crmSidebarPollers();

if (!canWrite('crm')) return;
?>
<!-- Walk-in quick capture -->
<button type="button" id="walkInFab" class="crm-fab" data-bs-toggle="modal" data-bs-target="#walkInModal"
        aria-label="Walk-in quick capture">
    <i class="fa fa-user-plus" aria-hidden="true"></i>
    <span class="crm-fab-label">Walk-in</span>
</button>

<div class="modal fade crm-modal" id="walkInModal" tabindex="-1" aria-labelledby="walkInTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <div class="crm-modal-title">
            <span class="crm-modal-ico"><i class="fa fa-user-plus" aria-hidden="true"></i></span>
            <div>
                <h5 class="modal-title" id="walkInTitle">Walk-in quick capture</h5>
                <p>Get them into the pipeline now; fill in the rest on the lead.</p>
            </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div id="walkInSuccess" class="crm-modal-done" style="display:none">
            <i class="fa fa-circle-check" aria-hidden="true"></i>
            <div>
                <strong id="walkInSuccessMsg">Lead captured.</strong>
                <a id="walkInViewLink" href="#" class="btn btn-sm btn-primary mt-2"><i class="fa fa-eye me-1"></i>Open the lead</a>
            </div>
        </div>
        <form id="walkInForm" autocomplete="off">
          <div class="mb-3">
            <label class="form-label fw-semibold" for="wiName">Name <span class="text-danger">*</span></label>
            <input type="text" id="wiName" class="form-control" placeholder="Customer's full name" required>
          </div>
          <div class="row g-3 mb-3">
            <div class="col-sm-6">
              <label class="form-label fw-semibold" for="wiPhone">Phone</label>
              <input type="tel" id="wiPhone" class="form-control" placeholder="07XX XXX XXX">
            </div>
            <div class="col-sm-6">
              <label class="form-label fw-semibold" for="wiSource">Source</label>
              <select id="wiSource" class="form-select">
                <option value="walk_in" selected>Walk-in</option>
                <option value="referral">Referral</option>
                <option value="phone_call">Phone Call</option>
                <option value="whatsapp">WhatsApp</option>
                <option value="facebook">Facebook</option>
                <option value="instagram">Instagram</option>
                <option value="other">Other</option>
              </select>
            </div>
          </div>
          <div>
            <label class="form-label fw-semibold" for="wiInterest">Interested in</label>
            <input type="text" id="wiInterest" class="form-control" placeholder="e.g. Toyota Prado, an SUV under 5M…">
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
        <button type="button" id="walkInSubmit" class="btn btn-primary btn-sm">
            <i class="fa fa-user-plus me-1"></i>Capture lead
        </button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
    'use strict';
    var submit = document.getElementById('walkInSubmit');
    var modal  = document.getElementById('walkInModal');
    if (!submit || !modal) return;
    function reset() {
        submit.disabled = false;
        submit.innerHTML = '<i class="fa fa-user-plus me-1"></i>Capture lead';
    }
    submit.addEventListener('click', function () {
        var name = document.getElementById('wiName').value.trim();
        if (!name) { document.getElementById('wiName').classList.add('is-invalid'); return; }
        submit.disabled = true;
        submit.innerHTML = '<i class="fa fa-spinner fa-spin me-1"></i>Saving…';
        var fd = new FormData();
        fd.append('name', name);
        fd.append('phone', document.getElementById('wiPhone').value.trim());
        fd.append('interested_in', document.getElementById('wiInterest').value.trim());
        fd.append('source', document.getElementById('wiSource').value);
        fetch('<?= BASE_URL ?>/modules/crm/api/quick_capture.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.success) {
                    document.getElementById('walkInForm').style.display = 'none';
                    document.getElementById('walkInSuccessMsg').textContent = d.name + ' is in the pipeline as a new lead.';
                    document.getElementById('walkInViewLink').href = d.view_url;
                    document.getElementById('walkInSuccess').style.display = '';
                    submit.style.display = 'none';
                } else if (d.duplicate) {
                    // Already a lead: say so, and offer the way to it.
                    reset();
                    var box = document.getElementById('walkInSuccess');
                    document.getElementById('walkInForm').style.display = 'none';
                    document.getElementById('walkInSuccessMsg').textContent = d.error;
                    var link = document.getElementById('walkInViewLink');
                    if (d.view_url) { link.href = d.view_url; link.style.display = ''; link.innerHTML = '<i class="fa fa-arrow-right me-1"></i>Open ' + (d.name || 'that lead'); }
                    else { link.style.display = 'none'; }
                    box.classList.add('is-dup');
                    box.style.display = '';
                    submit.style.display = 'none';
                } else {
                    reset();
                    alert(d.error || 'Something went wrong.');
                }
            })
            .catch(function () { reset(); alert('Network error. Please try again.'); });
    });
    modal.addEventListener('hidden.bs.modal', function () {
        document.getElementById('walkInForm').style.display = '';
        var box = document.getElementById('walkInSuccess');
        box.style.display = 'none';
        box.classList.remove('is-dup');
        var link = document.getElementById('walkInViewLink');
        link.style.display = '';
        link.innerHTML = '<i class="fa fa-eye me-1"></i>Open the lead';
        document.getElementById('walkInForm').reset();
        document.getElementById('wiName').classList.remove('is-invalid');
        submit.style.display = '';
        reset();
    });
}());
</script>
