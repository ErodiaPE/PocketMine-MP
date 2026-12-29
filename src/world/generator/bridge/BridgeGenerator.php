<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\world\generator\bridge;

use pocketmine\world\ChunkManager;
use pocketmine\world\format\Chunk;
use pocketmine\world\generator\Generator;
use pocketmine\world\generator\InvalidGeneratorOptionsException;
use function erodia_worldgen_chunk;
use function function_exists;
use function getenv;
use function ini_get;
use function is_dir;
use function is_file;
use const PHP_OS_FAMILY;

/** Each call returns a complete decorated chunk in the current worker. */
abstract class BridgeGenerator extends Generator{
	protected const DIMENSION = "overworld";

	private readonly bool $structures;

	/** Check configuration once, before scheduling any spawn chunks. */
	final public static function getConfigurationError() : ?string{
		if(!function_exists("erodia_worldgen_chunk")){
			return "Enable the worldgen PHP extension to generate " . static::DIMENSION . " terrain";
		}
		if(static::DIMENSION === "terraform"){
			$dir = ini_get("worldgen.terraform_dir");
			if($dir === false || $dir === "" || !is_file($dir . "/erodia-terraform.jar") || !is_file($dir . "/mappings.tsv") || !is_dir($dir . "/lib")){
				$installer = PHP_OS_FAMILY === "Windows" ? "install-terraform.cmd" : "./install-terraform.sh";
				return "Terraform requires Java 21 and its engine. Run $installer in the complete server package or set worldgen.terraform_dir in php.ini to the engine directory containing erodia-terraform.jar, mappings.tsv and lib/.";
			}
			$home = ini_get("worldgen.java_home");
			if($home === false || $home === ""){
				$home = getenv("JAVA_HOME");
			}
			if($home === false || $home === "" || !is_file($home . (PHP_OS_FAMILY === "Windows" ? "/bin/server/jvm.dll" : "/lib/server/libjvm.so"))){
				return "Set worldgen.java_home or JAVA_HOME to your Java 21 installation";
			}
		}
		return null;
	}

	final public function __construct(int $seed, string $preset){
		parent::__construct($seed, $preset);
		$error = self::validatePreset($preset);
		if($error !== null){
			throw $error;
		}
		$this->structures = $preset !== "structures=false";
	}

	final public static function validatePreset(string $preset) : ?InvalidGeneratorOptionsException{
		return match($preset){
			"", "structures=true", "structures=false" => null,
			default => new InvalidGeneratorOptionsException("Expected structures=true or structures=false")
		};
	}

	final public function generateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
		$world->setChunk($chunkX, $chunkZ, $this->generateTerrain($chunkX, $chunkZ));
	}

	/** @internal */
	final public function generateTerrain(int $chunkX, int $chunkZ) : Chunk{
		if(!function_exists("erodia_worldgen_chunk")){
			throw new GenerationException("Enable the worldgen PHP extension to generate " . static::DIMENSION . " terrain");
		}
		try{
			$data = erodia_worldgen_chunk(static::DIMENSION, $this->seed, $this->structures, $chunkX, $chunkZ);
		}catch(\Exception|\ValueError $e){
			throw new GenerationException($e->getMessage(), 0, $e);
		}
		return ChunkDecoder::decode($data);
	}

	final public function populateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
		// Generation already includes population.
	}
}
