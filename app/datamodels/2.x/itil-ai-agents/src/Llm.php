<?php

namespace ItilSuite\AI;

use ItilSuite\Config;

/** Le moteur ne répond pas : on s'arrête et on reprendra, sans rien inscrire sur les tickets */
class EngineDown extends \RuntimeException
{
}

/** Client du modèle de langage : Ollama (local) ou service compatible OpenAI */
class Llm
{
	public const MODULE = 'itil-ai-agents';

	public static function Setting(string $sKey, mixed $default = null): mixed
	{
		return Config::Get(self::MODULE, $sKey, $default);
	}

	public static function Url(): string
	{
		return preg_replace('#/(api/?|)$#', '', (string) self::Setting('url', 'http://ollama:11434'));
	}

	private static function IsOllama(): bool
	{
		return self::Setting('provider', 'ollama') === 'ollama';
	}

	private static function Call(string $sPath, ?array $aBody, int $iTimeout): array
	{
		$r = curl_init(self::Url().$sPath);
		$aHeaders = ['Content-Type: application/json'];
		if (($sKey = (string) self::Setting('api_key', '')) !== '') {
			$aHeaders[] = 'Authorization: Bearer '.$sKey;
		}
		curl_setopt_array($r, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $iTimeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => $aHeaders, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
		if ($aBody !== null) {
			curl_setopt($r, CURLOPT_POSTFIELDS, json_encode($aBody, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
		}
		$sOut = curl_exec($r);
		$iCode = curl_getinfo($r, CURLINFO_RESPONSE_CODE);
		$sError = curl_error($r);
		curl_close($r);
		$a = is_string($sOut) ? json_decode($sOut, true) : null;
		if ($iCode !== 200 || !is_array($a)) {
			$error = $a['error']['message'] ?? $a['error'] ?? $sError;
			throw new EngineDown(trim("HTTP $iCode ".(is_string($error) ? $error : '')));
		}

		return $a;
	}

	/**
	 * Réponse structurée, conforme à $aSchema (JSON Schema, un objet).
	 *
	 * @throws EngineDown moteur injoignable
	 * @throws \UnexpectedValueException réponse inexploitable
	 */
	public static function Ask(string $sSystem, string $sUser, array $aSchema, float $fTemperature = 0.0): array
	{
		$aMessages = [['role' => 'system', 'content' => $sSystem], ['role' => 'user', 'content' => $sUser]];
		$iTimeout = (int) self::Setting('timeout', 180);
		if (self::IsOllama()) {
			$a = self::Call('/api/chat', ['model' => self::Setting('model'), 'messages' => $aMessages, 'stream' => false, 'think' => false, 'format' => $aSchema, 'keep_alive' => '30m', 'options' => ['temperature' => $fTemperature, 'num_ctx' => (int) self::Setting('context', 8192)]], $iTimeout);
			$sText = $a['message']['content'] ?? '';
		} else {
			$a = self::Call('/chat/completions', ['model' => self::Setting('model'), 'messages' => $aMessages, 'temperature' => $fTemperature, 'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'reponse', 'schema' => $aSchema]]], $iTimeout);
			$sText = $a['choices'][0]['message']['content'] ?? '';
		}
		$aOut = json_decode($sText, true);
		if (!is_array($aOut)) {
			throw new \UnexpectedValueException('réponse du modèle illisible');
		}
		// Le format est demandé au moteur, mais tous ne le garantissent pas : il est vérifié ici
		foreach ($aSchema['properties'] as $sKey => $aDef) {
			if (!array_key_exists($sKey, $aOut)) {
				throw new \UnexpectedValueException("champ « $sKey » absent de la réponse");
			}
			$value = $aOut[$sKey];
			$bOk = match ($aDef['type']) {
				'string' => is_string($value), 'integer' => is_int($value) || (is_float($value) && floor($value) === $value), 'boolean' => is_bool($value), 'array' => is_array($value), default => true,
			};
			if (!$bOk || (isset($aDef['enum']) && !in_array($value, $aDef['enum'], true))) {
				throw new \UnexpectedValueException("valeur inattendue pour « $sKey »");
			}
		}

		return $aOut;
	}

	/** @return float[] vecteur normé */
	public static function Embed(string $sText): array
	{
		$sText = mb_substr($sText, 0, 6000);
		$aVector = self::IsOllama()
			? (self::Call('/api/embed', ['model' => self::Setting('embed_model'), 'input' => $sText, 'keep_alive' => '30m', 'truncate' => true], 120)['embeddings'][0] ?? [])
			: (self::Call('/embeddings', ['model' => self::Setting('embed_model'), 'input' => $sText], 120)['data'][0]['embedding'] ?? []);
		$fNorm = sqrt(array_sum(array_map(static fn ($v) => $v * $v, $aVector)));
		if ($fNorm == 0.0) {
			throw new EngineDown('vecteur vide');
		}

		return array_map(static fn ($v) => $v / $fNorm, $aVector);
	}

	/** @return array{ok: bool, error: string, models: string[], missing: string[]} */
	public static function Health(): array
	{
		try {
			$a = self::IsOllama() ? array_column(self::Call('/api/tags', null, 6)['models'] ?? [], 'name') : array_column(self::Call('/models', null, 6)['data'] ?? [], 'id');
		} catch (EngineDown $e) {
			return ['ok' => false, 'error' => $e->getMessage(), 'models' => [], 'missing' => []];
		}
		$aMissing = array_values(array_filter([(string) self::Setting('model'), (string) self::Setting('embed_model')], static fn ($s) => !in_array($s, $a, true) && !in_array("$s:latest", $a, true)));

		return ['ok' => $aMissing === [], 'error' => '', 'models' => $a, 'missing' => $aMissing];
	}
}
