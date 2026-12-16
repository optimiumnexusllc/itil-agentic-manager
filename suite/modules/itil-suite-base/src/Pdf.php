<?php

namespace ItilSuite;

use ItilBrand;

/** Document PDF aux couleurs de la marque */
class Pdf extends \TCPDF
{
	private array $aPrimary;

	public function __construct(private readonly string $sDocTitle, private readonly string $sDocSubtitle)
	{
		parent::__construct('P', 'mm', 'A4', true, 'UTF-8');
		$this->aPrimary = array_map('hexdec', str_split(ltrim(ItilBrand::Values('default')['primary'], '#'), 2));
		$this->SetCreator(ItilBrand::Name());
		$this->SetTitle("$sDocTitle, $sDocSubtitle");
		$this->SetMargins(18, 20, 18);
		$this->SetAutoPageBreak(true, 20);
		$this->setImageScale(1.25);
		$this->SetFont('dejavusans', '', 9.5);
		$this->AddPage();
		$sLogo = APPROOT.(ItilBrand::AssetUrl('mail_logo', 'default') ?? 'images/itop-logo-external.png');
		$sLogo = preg_replace('/\?.*$/', '', $sLogo) ?? '';
		if (preg_match('/\.(png|jpe?g)$/i', $sLogo) && is_file($sLogo) && ($a = getimagesize($sLogo)) !== false) {
			$fWidth = min(60, 14 * $a[0] / max(1, $a[1]));
			$this->Image($sLogo, 18, 18, $fWidth);
			$this->SetY(18 + $fWidth * $a[1] / $a[0] + 8);
		}
		$this->SetFont('dejavusans', 'B', 22);
		$this->MultiCell(0, 0, $sDocTitle, 0, 'L');
		$this->SetFont('dejavusans', '', 12);
		$this->SetTextColor(80, 92, 96);
		$this->MultiCell(0, 0, $sDocSubtitle, 0, 'L');
		$this->SetTextColor(20, 34, 38);
		$this->Ln(6);
	}

	public function Header(): void
	{
	}

	public function Footer(): void
	{
		$this->SetY(-14);
		$this->SetFont('dejavusans', '', 7.5);
		$this->SetTextColor(95, 105, 110);
		$this->Cell(0, 5, ItilBrand::Name().', '.$this->sDocTitle.', '.$this->sDocSubtitle, 0, 0, 'L');
		$this->Cell(0, 5, $this->getAliasNumPage().' / '.$this->getAliasNbPages(), 0, 0, 'R');
	}

	private function Room(float $fHeight): void
	{
		$this->GetY() + $fHeight > 275 && $this->AddPage();
	}

	public function Heading(string $s): void
	{
		$this->Room(30);
		$this->Ln(4);
		$this->SetFont('dejavusans', 'B', 13);
		$this->MultiCell(0, 0, $s, 0, 'L');
		$this->Ln(1.5);
		$this->SetFont('dejavusans', '', 9.5);
	}

	public function Paragraph(string $s): void
	{
		$this->SetFont('dejavusans', '', 9.5);
		$this->MultiCell(0, 0, $s, 0, 'L');
		$this->Ln(2);
	}

	/** @param array<int, array{0: string, 1: string, 2?: string}> $aFigures libellé, valeur, précision */
	public function Figures(array $aFigures): void
	{
		foreach (array_chunk($aFigures, 4) as $aRow) {
			$this->Room(24);
			$fY = $this->GetY();
			foreach ($aRow as $i => $a) {
				$fX = 18 + $i * 43.5;
				$this->SetXY($fX, $fY);
				$this->SetFont('dejavusans', 'B', 17);
				$this->Cell(42, 8, $a[1], 0, 2, 'L', false, '', 1);
				$this->SetFont('dejavusans', '', 8);
				$this->MultiCell(41, 0, $a[0].(($a[2] ?? '') !== '' ? "\n".$a[2] : ''), 0, 'L', false, 1, $fX);
			}
			$this->SetY($fY + 22);
		}
	}

	/** @param array<int, array{0: string, 1: float, 2?: string}> $aColumns titre, part de la largeur, alignement */
	public function Table(array $aColumns, array $aRows): void
	{
		$fTotal = array_sum(array_column($aColumns, 1));
		$aWidths = array_map(static fn ($c) => 174 * $c[1] / $fTotal, $aColumns);
		$fnHead = function () use ($aColumns, $aWidths): void {
			$this->SetFont('dejavusans', 'B', 8);
			$this->SetDrawColor(...$this->aPrimary);
			$this->SetLineWidth(0.5);
			foreach ($aColumns as $i => $c) {
				$this->Cell($aWidths[$i], 6.5, $c[0], 'B', 0, $c[2] ?? 'L', false, '', 1);
			}
			$this->Ln();
			$this->SetLineWidth(0.1);
			$this->SetDrawColor(205, 212, 214);
			$this->SetFont('dejavusans', '', 8);
		};
		$this->Room(16);
		$fnHead();
		foreach ($aRows as $aRow) {
			$fHeight = 5.5;
			foreach ($aRow as $i => $s) {
				$fHeight = max($fHeight, $this->getStringHeight($aWidths[$i], (string) $s) + 1.6);
			}
			if ($this->GetY() + $fHeight > 275) {
				$this->AddPage();
				$fnHead();
			}
			$fX = 18.0;
			$fY = $this->GetY();
			foreach ($aRow as $i => $s) {
				$this->MultiCell($aWidths[$i], $fHeight, (string) $s, 'B', $aColumns[$i][2] ?? 'L', false, 0, $fX, $fY, true, 0, false, true, $fHeight, 'M');
				$fX += $aWidths[$i];
			}
			$this->SetXY(18, $fY + $fHeight);
		}
		$this->Ln(3);
	}

	/** Courbes sur un même axe partant de zéro. @param array<string, float[]> $aSeries deux au plus : la première en couleur, la seconde en gris */
	public function Lines(array $aLabels, array $aSeries): void
	{
		$this->Room(62);
		$fTop = $this->GetY() + 8;
		$fMax = max(1, ...array_map(static fn ($a) => max([0, ...$a]), array_values($aSeries)));
		$fStep = 10 ** floor(log10($fMax));
		$fStep = $fMax / $fStep > 5 ? 2 * $fStep : ($fMax / $fStep > 2 ? $fStep : $fStep / 2);
		$fStep = max(1, $fStep);
		$fMax = ceil($fMax / $fStep) * $fStep;
		$fnX = static fn (int $i) => 28 + $i * 158 / max(1, count($aLabels) - 1);
		$fnY = static fn (float $f) => $fTop + 42 - 42 * $f / $fMax;
		$this->SetFont('dejavusans', '', 7);
		$this->SetLineWidth(0.1);
		for ($f = 0; $f <= $fMax; $f += $fStep) {
			$this->SetDrawColor(222, 227, 229);
			$this->Line(28, $fnY($f), 186, $fnY($f));
			$this->SetXY(16, $fnY($f) - 2);
			$this->Cell(10, 4, (string) round($f), 0, 0, 'R');
		}
		foreach ($aLabels as $i => $s) {
			if ($i % max(1, (int) ceil(count($aLabels) / 12)) === 0) {
				$this->SetXY($fnX($i) - 8, $fTop + 43);
				$this->Cell(16, 4, $s, 0, 0, 'C');
			}
		}
		$n = 0;
		foreach ($aSeries as $sName => $aValues) {
			$aColor = $n === 0 ? $this->aPrimary : [120, 130, 134];
			$this->SetDrawColor(...$aColor);
			$this->SetFillColor(...$aColor);
			$this->SetLineStyle(['width' => 0.6, 'dash' => $n === 0 ? 0 : '2,1', 'color' => $aColor]);
			foreach ($aValues as $i => $f) {
				$i > 0 && $this->Line($fnX($i - 1), $fnY($aValues[$i - 1]), $fnX($i), $fnY($f));
			}
			$this->Line(28 + $n * 60, $fTop - 5, 36 + $n * 60, $fTop - 5);
			$this->SetXY(37 + $n * 60, $fTop - 7.2);
			$this->Cell(48, 4, $sName);
			$n++;
		}
		$this->SetLineStyle(['width' => 0.1, 'dash' => 0, 'color' => [205, 212, 214]]);
		$this->SetXY(18, $fTop + 50);
	}

	public function Bytes(): string
	{
		return $this->Output('', 'S');
	}
}
