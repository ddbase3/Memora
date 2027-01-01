<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of Memora for BASE3 Framework.
 *
 * Memora is a modular XRM/CRM backend and knowledge graph for BASE3.
 * It provides structured entities, relations, metadata and tags.
 * ResourceFoundation contracts govern its shared entity services.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de/v/memora
 * https://github.com/ddbase3/Memora
 **********************************************************************/

namespace Base3\Memora\SettingsTab;

use Base3\UiFoundation\Settings\AbstractFeatureSettingsTab;

final class CrmentriesSettingsTab extends AbstractFeatureSettingsTab {

	public function getParentTabName(): ?string {
		return 'crmsettingstab';
	}

	public function getDisplayName(): ?string {
		return 'crmentriesdisplay';
	}

	public function getOrder(): int {
		return 10;
	}
}
