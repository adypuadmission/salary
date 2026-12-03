<?php
/* Markup for the Pre-Run Review pop-up. Any button with data-review-open opens it. */
function review_modal(string $ym, bool $autoOpen = false): string {
    $GLOBALS['__extra_js'][] = 'assets/review.js';
    $cfg = json_encode(['month' => $ym, 'label' => month_label($ym), 'csrf' => csrf(), 'auto' => $autoOpen, 'user' => me()['name'] ?? '']);
    return <<<HTML
<link rel="stylesheet" href="assets/review.css">
<div class="modal fade rv-modal" id="rvModal" tabindex="-1" data-backdrop="static" data-keyboard="false" aria-labelledby="rvTitle" aria-hidden="true">
 <div class="modal-dialog rv-dialog"><div class="modal-content rv-content">
  <div class="rv-head">
   <div class="rv-head-l"><div class="rv-eyebrow"><i class="fas fa-shield-alt"></i> Pre-run review · check once before the final sheet</div>
    <h3 id="rvTitle">Final Salary Review <span class="rv-mon"></span></h3>
    <div class="rv-sub">Everything that goes into this month's salary, in one window. Change anything that is wrong, then confirm.</div></div>
   <ol class="rv-steps"><li data-s="1"><b>1</b>Review</li><li data-s="2"><b>2</b>Edit</li><li data-s="3"><b>3</b>Confirm</li><li data-s="4"><b>4</b>Generated</li></ol>
   <button type="button" class="rv-x" id="rvClose" title="Close">&times;</button>
  </div>
  <div class="rv-body" id="rvBody"><div class="rv-loading"><div class="rv-spin"></div>Calculating every salary for a dry run…</div></div>
  <div class="rv-foot" id="rvFoot"></div>
 </div></div>
</div>
<script>window.RV_CFG = $cfg;</script>
HTML;
}
