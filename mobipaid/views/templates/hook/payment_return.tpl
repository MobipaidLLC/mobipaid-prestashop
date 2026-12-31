{**
 * Copyright © Mobipaid.
 * Licensed under the GNU General Public License v3.0 or later; see LICENSE.
 *}
<p class="alert {if $mobipaid_is_paid}alert-success{else}alert-info{/if}" role="status">
 {$mobipaid_text|escape:'html':'UTF-8':false}
</p>
