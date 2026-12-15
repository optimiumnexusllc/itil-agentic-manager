<?php

/**
 * Copyright (C) 2013-2024 Combodo SAS
 *
 * This file is part of iTop.
 *
 * iTop is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * iTop is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 */

namespace Combodo\iTop\Hook;

use AbstractPortalUIExtension;
use Combodo\iTop\Extension\AttributesVisualBeautifier\Helper\ConfigHelper;
use Combodo\iTop\Extension\AttributesVisualBeautifier\Helper\CustomizationsManager;
use RequestStatusBeautifierPortal;
use Symfony\Component\DependencyInjection\Container;
use utils;

/**
 * Class PortalUIExtension
 *
 * @package Combodo\iTop\Hook
 * @author  Guillaume lajarige <guillaume.lajarige@combodo.com>
 * @since   1.0.0
 */
class PortalUIExtension extends AbstractPortalUIExtension
{
	/**
	 * Returns an array of CSS file urls
	 *
	 * @param \Symfony\Component\DependencyInjection\Container $oContainer
	 *
	 * @return array
	 * @throws \Exception
	 */
	public function GetCSSFiles(Container $oContainer)
	{
		$aCSSFiles = array();

		// Check if disabled for backoffice
		if (!ConfigHelper::IsAllowed($_ENV['PORTAL_ID']))
		{
			return $aCSSFiles;
		}

		$aSCSSFiles = CustomizationsManager::GetSCSSFiles();
		foreach ($aSCSSFiles as $sSCSSFile)
		{
			$aCSSFiles[] = utils::GetAbsoluteUrlAppRoot().utils::GetCSSFromSASS($sSCSSFile);
		}

		return $aCSSFiles;
	}
}
