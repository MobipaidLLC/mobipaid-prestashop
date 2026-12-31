{**
 * Copyright © Mobipaid.
 * Licensed under the GNU General Public License v3.0 or later; see LICENSE.
 *}
<div class="card mt-2" id="mobipaid-payment">
 <div class="card-header">
  <h3 class="card-header-title">Mobipaid</h3>
 </div>
 <div class="card-body">
  {if $mobipaid_warning}
   <div class="alert alert-warning" role="alert">{$mobipaid_warning|escape:'html':'UTF-8':false}</div>
  {/if}
  <dl class="row mb-0">
   {foreach $mobipaid_rows as $label => $value}
    <dt class="col-sm-3">{$label|escape:'html':'UTF-8':false}</dt>
    <dd class="col-sm-9">{$value|escape:'html':'UTF-8':false}</dd>
   {/foreach}
  </dl>
 </div>
</div>
