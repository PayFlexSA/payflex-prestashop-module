{*
* 2007-2018 PrestaShop
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
* DISCLAIMER
*
* Do not edit or add to this file if you wish to upgrade PrestaShop to newer
* versions in the future. If you wish to customize PrestaShop for your
* needs please refer to http://www.prestashop.com for more information.
*
*  @author    PrestaShop SA <contact@prestashop.com>
*  @copyright 2007-2018 PrestaShop SA
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*}

{if isset($payflex_has_legacy) && $payflex_has_legacy}
<div class="alert alert-warning">
	<p><strong>{l s='A previous version of this module was found' d='Modules.Payflex.Admin'}</strong></p>
	<p>
		{l s='An older copy of this module (named "%s") is still present on your server. It is no longer used and is kept only from a previous installation. Removing it prevents it from showing up as a duplicate in your module list and avoids confusion.' sprintf=[$payflex_legacy_name] d='Modules.Payflex.Admin'}
	</p>
	<form method="post" action="{$payflex_legacy_action|escape:'html':'UTF-8'}">
		<button type="submit" name="submitPayflexRemoveLegacy" class="btn btn-warning"
			onclick="return confirm('{l s='Remove the previous version of the module now?' d='Modules.Payflex.Admin' js=1}');">
			<i class="icon icon-trash"></i> {l s='Remove the old module' d='Modules.Payflex.Admin'}
		</button>
	</form>
</div>
{/if}

<div class="panel">
	<h3><i class="icon icon-refresh"></i> {l s='Version' d='Modules.Payflex.Admin'}</h3>
	<p>
		{l s='Installed version:' d='Modules.Payflex.Admin'} <strong>{$payflex_current_version|escape:'html':'UTF-8'}</strong>
		{if $payflex_latest_version}
			&nbsp;&mdash;&nbsp; {l s='Latest available:' d='Modules.Payflex.Admin'} <strong>{$payflex_latest_version|escape:'html':'UTF-8'}</strong>
		{/if}
	</p>

	{if $payflex_update_available}
		<div class="alert alert-info">
			<p>
				<strong>{l s='A new version of Payflex is available.' d='Modules.Payflex.Admin'}</strong>
				{if $payflex_latest_notes_url}
					&nbsp;<a href="{$payflex_latest_notes_url|escape:'html':'UTF-8'}" target="_blank" rel="noopener noreferrer">{l s='View the release notes' d='Modules.Payflex.Admin'}</a>.
				{/if}
			</p>
			{if $payflex_composer_managed}
				<p>
					{l s='This module is managed by Composer. Update it from your PrestaShop root so that composer.lock stays in sync:' d='Modules.Payflex.Admin'}
				</p>
				<pre style="margin-bottom:0;">{$payflex_composer_command|escape:'html':'UTF-8'}</pre>
			{else}
				<form method="post" action="{$payflex_update_action|escape:'html':'UTF-8'}" style="display:inline-block; margin-right:10px;">
					{if $payflex_latest_has_package}
						<button type="submit" name="submitPayflexUpdate" class="btn btn-primary"
							onclick="return confirm('{l s='Download and install the new version now? Your settings and orders are kept.' d='Modules.Payflex.Admin' js=1}');">
							<i class="icon icon-download"></i> {l s='Update now' d='Modules.Payflex.Admin'}
						</button>
					{else}
						<span class="text-muted">{l s='Automatic download is unavailable for this release. Please update manually from the release page.' d='Modules.Payflex.Admin'}</span>
					{/if}
				</form>
			{/if}
		</div>
	{else}
		<p class="text-muted">{l s='You are running the latest version.' d='Modules.Payflex.Admin'}</p>
	{/if}

	<form method="post" action="{$payflex_update_action|escape:'html':'UTF-8'}" style="display:inline-block;">
		<button type="submit" name="submitPayflexCheckUpdate" class="btn btn-default">
			<i class="icon icon-refresh"></i> {l s='Check for updates' d='Modules.Payflex.Admin'}
		</button>
	</form>
</div>

<!-- Nav tabs -->
<ul class="nav nav-tabs" role="tablist">
	<li class="active"><a href="#template_1" role="tab" data-toggle="tab">Payflex</a></li>
</ul>

<!-- Tab panes -->
<div class="tab-content">
	<div class="tab-pane active" id="template_1">{include file='./template_about.tpl'}</div>
</div>
