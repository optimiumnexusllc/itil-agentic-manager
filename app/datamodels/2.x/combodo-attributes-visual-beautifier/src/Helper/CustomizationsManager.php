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

namespace Combodo\iTop\Extension\AttributesVisualBeautifier\Helper;

use MetaModel;
use utils;

class CustomizationsManager
{
	/**
	 * Return the SCSS files for the customizations
	 *
	 * @return array
	 * @throws \CoreException
	 */
	public static function GetSCSSFiles()
	{
		$aSCSSFiles = array();

		$sModuleCSSFolderRelPath = 'env-'.utils::GetCurrentEnvironment().'/'.ConfigHelper::GetModuleCode().'/asset/css/';
		$sModuleCSSFolderAbsPath = utils::GetAbsoluteModulePath(ConfigHelper::GetModuleCode()).'asset/css/';

		// Customizations file
		clearstatcache();
		$sCustomizationsSCSSFileRelPath = $sModuleCSSFolderRelPath.'customizations.scss';
		$sCustomizationsSCSSFileAbsPath = $sModuleCSSFolderAbsPath.'customizations.scss';

		// - Generate if not already exists
		if (!file_exists($sCustomizationsSCSSFileAbsPath) && (is_writable($sModuleCSSFolderAbsPath)))
		{
			static::GenerateCustomizationsSCSSFile($sCustomizationsSCSSFileAbsPath, $sModuleCSSFolderRelPath);
		}
		// - Regenerate if conf. file changed
		elseif (@filemtime(utils::GetConfigFilePath()) > @filemtime($sCustomizationsSCSSFileAbsPath))
		{
			static::GenerateCustomizationsSCSSFile($sCustomizationsSCSSFileAbsPath, $sModuleCSSFolderRelPath);
		}

		// - Add file if we were able to create it
		if (file_exists($sCustomizationsSCSSFileAbsPath))
		{
			$aSCSSFiles[] = $sCustomizationsSCSSFileRelPath;
		}

		return $aSCSSFiles;
	}

	/**
	 * Create the $sSCSSFileAbsPath file with the generated SCSS
	 *
	 * @param string $sSCSSFileAbsPath
	 * @param string $sModuleCSSFolderRelPath
	 *
	 * @throws \CoreException
	 * @throws \Exception
	 */
	protected static function GenerateCustomizationsSCSSFile($sSCSSFileAbsPath, $sModuleCSSFolderRelPath)
	{
		$sSCSSCustomizations = "";

		// Retrieve conf. parameters
		$aDefaultStyle = ConfigHelper::GetModuleSetting('default_style');
		$aClassesParams = ConfigHelper::GetModuleSetting('classes');

		// Prepare data for classes defined in the conf. parameters
		foreach ($aClassesParams as $sParentClass => $aParams)
		{
			// Note: Merge instead of purely set it array as $aParams can contains 0/1/2 colors.
			$aClassDefaultStyle = array_merge(
				$aDefaultStyle,
				isset($aParams['default_style']) ? $aParams['default_style'] : array()
			);
			$sAttCode = (isset($aParams['field_code'])) ? $aParams['field_code'] : ConfigHelper::DEFAULT_CLASS_STATE_ATTCODE;
			$aAttValuesStyle = (isset($aParams['field_values'])) ? $aParams['field_values'] : array();

			// Propagate data to child classes (except when it's already explicitly defined in the conf. parameters)
			$aChildClasses = MetaModel::EnumChildClasses($sParentClass, ENUM_CHILD_CLASSES_ALL);
			foreach ($aChildClasses as $sChildClass)
			{
				// Skip child class if "overload" explicitly defined in the conf. parameters
				if (($sChildClass !== $sParentClass) && array_key_exists($sChildClass, $aClassesParams))
				{
					continue;
				}

				// Check that att. code is valid for class
				if (!MetaModel::IsValidAttCode($sChildClass, $sAttCode))
				{
					$sSCSSCustomizations .= "/* Cannot generate SCSS for {$sChildClass}::{$sAttCode} as {$sAttCode} is not a valid attribute */";
					continue;
				}

				$sSCSSCustomizations .= static::GenerateSCSSForClassAttribute($sChildClass, $sAttCode, $aAttValuesStyle, $aClassDefaultStyle);
			}
		}

		$sSCSSFileContent = '@import "../'.$sModuleCSSFolderRelPath.'variables.scss";'."\n";
		$sSCSSFileContent .= $sSCSSCustomizations;
		@file_put_contents($sSCSSFileAbsPath, $sSCSSFileContent);
	}

	/**
	 * Return the SCSS for $sClass::$sAttCode in the backoffice
	 *
	 * @param string $sClass
	 * @param string $sAttCode
	 * @param array  $aAttValuesStyle
	 * @param array  $aDefaultStyle
	 *
	 * @return string
	 */
	protected static function GenerateSCSSForClassAttribute($sClass, $sAttCode, $aAttValuesStyle, $aDefaultStyle)
	{
		$sSCSS = <<<SCSS
/*********************************************/
/* Customizations for {$sClass}::{$sAttCode} */
/*********************************************/
SCSS;

		// Base rule
		$sSCSS .= <<<SCSS
/* {$sClass} specifics for the end-users portal */
body[data-gui-type="portal"]{
	/* Object details */
	.object-details[data-object-class="{$sClass}"]{
		*[data-attribute-code="{$sAttCode}"][data-attribute-flag-read-only="true"]{
			.form-control-static{
				@extend %status-details-base-style;
				min-height: 0; /* Overload rules */
				margin: 0 0 0.5rem 0; /* Margin bottom to realign field with others on the same line */
				padding: 0.5rem 0.8rem;
				font-size: 12px;
			}
		}
	}
	/* Object list */
	.object-list{
		span[data-object-class="{$sClass}"][data-attribute-code="{$sAttCode}"] {
				@extend %status-list-base-style;
	
				&::before{
					@extend %status-list-dot-base-style;
					margin-right: 0.8rem;
				}
		}
	}
}

SCSS;

		// Default colors
		$sIconRule = "";
		if (isset($aDefaultStyle['icon_code']) && !empty($aDefaultStyle['icon_code']))
		{
			$sIconRule = <<<SCSS
&::before{
	@extend %status-icon;
	content: "\\{$aDefaultStyle['icon_code']}";
}
SCSS;
		}

		$sSCSS .= <<<SCSS
/* Default style */
body[data-gui-type="portal"]{
	.object-details[data-object-class="{$sClass}"] *[data-attribute-code="{$sAttCode}"][data-attribute-flag-read-only="true"],
	.object-list span[data-object-class="{$sClass}"][data-attribute-code="{$sAttCode}"]{
		&[data-value-raw]{
			.form-control-static{
				color: {$aDefaultStyle['secondary_color']};
				background-color: {$aDefaultStyle['primary_color']};
				{$sIconRule}
			}
			  &::before{
				color: {$aDefaultStyle['secondary_color']};
				background-color: {$aDefaultStyle['primary_color']};
			}
		}
	}
}
SCSS;

		// Defined schemes
		foreach ($aAttValuesStyle as $sAttValueCode => $aStyle)
		{
			$sIconRule = "";
			if (isset($aStyle['icon_code']) && !empty($aStyle['icon_code']))
			{
				$sIconRule = <<<SCSS
&::before{
	@extend %status-icon;
	content: "\\{$aStyle['icon_code']}";
}
SCSS;
			}

			$sSCSS .= <<<SCSS
/* Style for value "{$sAttValueCode}" */
body[data-gui-type="portal"]{
	.object-details[data-object-class="{$sClass}"] *[data-attribute-code="{$sAttCode}"][data-attribute-flag-read-only="true"],
	.object-list span[data-object-class="{$sClass}"][data-attribute-code="{$sAttCode}"]{
		&[data-value-raw="{$sAttValueCode}"]{
			.form-control-static{
				color: {$aStyle['secondary_color']};
				background-color: {$aStyle['primary_color']};
				{$sIconRule}
			}
			&::before{
				color: {$aStyle['secondary_color']};
				background-color: {$aStyle['primary_color']};
			}
		}
	}
}
SCSS;

		}

		return $sSCSS;
	}
}