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

namespace pocketmine\world\format\io\leveldb;

use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\data\bedrock\block\convert\BlockStateToObjectDeserializer;
use pocketmine\data\bedrock\block\convert\UnsupportedBlockStateException;
use pocketmine\data\bedrock\WorldDataVersions;
use pocketmine\nbt\LittleEndianNbtSerializer;
use pocketmine\nbt\NBT;
use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\utils\Binary;
use pocketmine\utils\BinaryDataException;
use pocketmine\utils\BinaryStream;
use pocketmine\utils\Utils;
use pocketmine\VersionInfo;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\BaseWorldProvider;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\ChunkUtils;
use pocketmine\world\format\io\data\BedrockWorldData;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use pocketmine\world\format\io\exception\UnsupportedWorldFormatException;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\WorldData;
use pocketmine\world\format\io\WritableWorldProvider;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\WorldCreationOptions;
use Symfony\Component\Filesystem\Path;
use function array_map;
use function array_values;
use function chr;
use function count;
use function defined;
use function extension_loaded;
use function file_exists;
use function function_exists;
use function implode;
use function is_dir;
use function method_exists;
use function mkdir;
use function nbt_read;
use function nbt_read_multiple;
use function nbt_write;
use function nbt_write_multiple;
use function ord;
use function str_repeat;
use function strlen;
use function substr;
use function substr_compare;
use function trim;
use function unpack;
use const LEVELDB_ZLIB_RAW_COMPRESSION;
use const NBT_FORMAT_LITTLE_ENDIAN;

class LevelDB extends BaseWorldProvider implements WritableWorldProvider{

	protected const FINALISATION_NEEDS_INSTATICKING = 0;
	protected const FINALISATION_NEEDS_POPULATION = 1;
	protected const FINALISATION_DONE = 2;

	protected const ENTRY_FLAT_WORLD_LAYERS = "game_flatworldlayers";

	protected const CURRENT_LEVEL_CHUNK_VERSION = WorldDataVersions::CHUNK;
	protected const CURRENT_LEVEL_SUBCHUNK_VERSION = WorldDataVersions::SUBCHUNK;

	private const CAVES_CLIFFS_EXPERIMENTAL_SUBCHUNK_KEY_OFFSET = 4;

	private const BLOCK_STATE_READ_PREFIX_BYTES = 40;
	private const BLOCK_STATE_READ_STANDARD_HEADER = "\x0a\x00\x00\x08\x04\x00name";
	private const BLOCK_STATE_READ_STANDARD_HEADER_LEN = 10;
	private const BLOCK_STATE_READ_MAX_NAME_LEN = 128;
	private const BLOCK_STATE_READ_MAX_BYTES = 1024;
	private const BLOCK_STATE_READ_MAX_ENTRIES = 4096;
	private const BLOCK_STATE_READ_MAX_PER_PREFIX = 32;
	private const BLOCK_STATE_WRITE_MAX_BYTES = 4096;
	private const BLOCK_STATE_WRITE_MAX_ENTRIES = 4096;
	private const EMPTY_TAG_CACHE_LIMIT = 16384;

	/**
	 * Internal state IDs of recently read blockstates, along with their complete NBT.
	 * @var array<string, list<array{string, int}>>
	 */
	private array $blockStateReadCache = [];
	private int $blockStateReadCacheSize = 0;
	private int $blockStateReadCacheDeserializerRevision = -1;
	private int $blockStateReadCacheUpgraderRevision = -1;
	/** @var array<int, string> */
	private array $blockStateWriteCache = [];
	private ?LittleEndianNbtSerializer $nbtSerializer = null;
	private bool $supportsAsyncWrite = false;
	private bool $supportsBackgroundReads = false;

	protected \LevelDB $db;

	/**
	 * Chunks which may still be waiting to be written in the background.
	 * @var true[]
	 * @phpstan-var array<string, true>
	 */
	private array $pendingWrites = [];
	/** @var bool[] Used for every read of the chunk which is being loaded. */
	private array $readOptions = ["fill_cache" => true];

	/** @var array<string, bool>|null Last successful tag-free writes by chunk index, or null after raw database access. */
	private ?array $savedEmptyTags = [];

	private static function checkForLevelDBExtension() : void{
		if(!extension_loaded('leveldb')){
			throw new UnsupportedWorldFormatException("The leveldb PHP extension is required to use this world format");
		}

		if(!defined('LEVELDB_ZLIB_RAW_COMPRESSION')){
			throw new UnsupportedWorldFormatException("Given version of php-leveldb doesn't support zlib raw compression");
		}
	}

	/**
	 * @throws \LevelDBException
	 */
	private static function createDB(string $path) : \LevelDB{
		return new \LevelDB(Path::join($path, "db"), [
			"compression" => LEVELDB_ZLIB_RAW_COMPRESSION,
			"block_size" => 64 * 1024 //64KB, big enough for most chunks
		]);
	}

	public function __construct(string $path, \Logger $logger){
		self::checkForLevelDBExtension();
		if($this::class !== self::class){
			// Subclasses may write through the protected database handle directly.
			$this->savedEmptyTags = null;
		}
		parent::__construct($path, $logger);

		try{
			$this->db = self::createDB($path);
		}catch(\LevelDBException $e){
			//we can't tell the difference between errors caused by bad permissions and actual corruption :(
			throw new CorruptedWorldException(trim($e->getMessage()), 0, $e);
		}
		$this->supportsAsyncWrite = defined('LEVELDB_HAS_ASYNC_WRITE');
		$this->supportsBackgroundReads = method_exists($this->db, 'prefetchAsync');
	}

	protected function loadLevelData() : WorldData{
		return new BedrockWorldData(Path::join($this->getPath(), "level.dat"));
	}

	public function getWorldMinY() : int{
		return -64;
	}

	public function getWorldMaxY() : int{
		return 320;
	}

	public static function isValid(string $path) : bool{
		return file_exists(Path::join($path, "level.dat")) && is_dir(Path::join($path, "db"));
	}

	public static function generate(string $path, string $name, WorldCreationOptions $options) : void{
		self::checkForLevelDBExtension();

		$dbPath = Path::join($path, "db");
		if(!file_exists($dbPath)){
			mkdir($dbPath, 0777, true);
		}

		BedrockWorldData::generate($path, $name, $options);
	}

	/**
	 * @throws CorruptedChunkException
	 */
	protected function deserializeBlockPalette(BinaryStream $stream, \Logger $logger) : PalettedBlockArray{
		return $this->decodeBlockPalette($stream, $logger, false);
	}

	/** @throws CorruptedChunkException */
	private function decodeBlockPalette(BinaryStream $stream, \Logger $logger, bool $cacheBlockStates) : PalettedBlockArray{
		$bitsPerBlock = $stream->getByte() >> 1;

		try{
			$words = $stream->get(PalettedBlockArray::getExpectedWordArraySize($bitsPerBlock));
		}catch(\InvalidArgumentException $e){
			throw new CorruptedChunkException("Failed to deserialize paletted storage: " . $e->getMessage(), 0, $e);
		}
		$palette = [];

		if($bitsPerBlock === 0){
			$paletteSize = 1;
			/*
			 * Due to code copy-paste in a public plugin, some PM4 worlds have 0 bpb palettes with a length prefix.
			 * This is invalid and does not happen in vanilla.
			 * These palettes were accepted by PM4 despite being invalid, but PM5 considered them corrupt, causing loss
			 * of data. Since many users were affected by this, a workaround is therefore necessary to allow PM5 to read
			 * these worlds without data loss.
			 *
			 * References:
			 * - https://github.com/Refaltor77/CustomItemAPI/issues/68
			 * - https://github.com/pmmp/PocketMine-MP/issues/5911
			 */
			$offset = $stream->getOffset();
			$byte1 = $stream->getByte();
			$stream->setOffset($offset); //reset offset

			if($byte1 !== NBT::TAG_Compound){ //normally the first byte would be the NBT of the blockstate
				$susLength = $stream->getLInt();
				if($susLength !== 1){ //make sure the data isn't complete garbage
					throw new CorruptedChunkException("CustomItemAPI borked 0 bpb palette should always have a length of 1");
				}
				$logger->error("Unexpected palette size for 0 bpb palette");
				$cacheBlockStates = false;
			}
		}else{
			$paletteSize = $stream->getLInt();
		}

		if(!$this->blockStateDeserializer instanceof BlockStateToObjectDeserializer){
			$cacheBlockStates = false; //no way to know if its mappings have changed
		}elseif($cacheBlockStates){
			//Plugins can replace mappings and add upgrade schemas after a chunk has been loaded.
			$deserializerRevision = $this->blockStateDeserializer->getRevision();
			$upgraderRevision = $this->blockDataUpgrader->getBlockStateUpgrader()->getRevision();
			if($deserializerRevision !== $this->blockStateReadCacheDeserializerRevision || $upgraderRevision !== $this->blockStateReadCacheUpgraderRevision){
				$this->blockStateReadCache = [];
				$this->blockStateReadCacheSize = 0;
				$this->blockStateReadCacheDeserializerRevision = $deserializerRevision;
				$this->blockStateReadCacheUpgraderRevision = $upgraderRevision;
			}
		}

		$blockDecodeErrors = [];
		$buffer = $stream->getBuffer();
		$bufferSize = strlen($buffer);

		for($i = 0; $i < $paletteSize; ++$i){
			$start = $stream->getOffset();
			$prefix = null;
			$minCachedLength = self::BLOCK_STATE_READ_PREFIX_BYTES;
			if($cacheBlockStates){
				$remaining = $bufferSize - $start;
				if($remaining >= self::BLOCK_STATE_READ_STANDARD_HEADER_LEN + 2 &&
					substr_compare($buffer, self::BLOCK_STATE_READ_STANDARD_HEADER, $start, self::BLOCK_STATE_READ_STANDARD_HEADER_LEN) === 0){
					$nameLen = ord($buffer[$start + 10]) | (ord($buffer[$start + 11]) << 8);
					if($nameLen > 0 && $nameLen <= self::BLOCK_STATE_READ_MAX_NAME_LEN && $remaining >= 12 + $nameLen){
						// Key standard blockstates by full block name so long names don't collide on a 40-byte prefix.
						$prefix = "\x00" . substr($buffer, $start + 12, $nameLen);
						$minCachedLength = 12 + $nameLen;
					}
				}
				if($prefix === null && $remaining >= self::BLOCK_STATE_READ_PREFIX_BYTES){
					$prefix = substr($buffer, $start, self::BLOCK_STATE_READ_PREFIX_BYTES);
				}
				if($prefix !== null){
					// A prefix only selects candidates. Match the complete root before skipping any bytes.
					foreach($this->blockStateReadCache[$prefix] ?? [] as [$bytes, $stateId]){
						$length = strlen($bytes);
						if($remaining >= $length && substr_compare($buffer, $bytes, $start, $length) === 0){
							$palette[] = $stateId;
							$stream->setOffset($start + $length);
							continue 2;
						}
					}
				}
			}
			try{
				$offset = $start;
				$blockStateNbt = (function_exists('nbt_read') ?
					nbt_read($buffer, NBT_FORMAT_LITTLE_ENDIAN, $offset) :
					($this->nbtSerializer ??= new LittleEndianNbtSerializer())->read($buffer, $offset)
				)->mustGetCompoundTag();
				$stream->setOffset($offset);
			}catch(NbtDataException $e){
				throw new CorruptedChunkException("Invalid blockstate NBT at offset $i in paletted storage: " . $e->getMessage(), 0, $e);
			}

			//TODO: remember data for unknown states so we can implement them later
			try{
				$blockStateData = $this->blockDataUpgrader->upgradeBlockStateNbt($blockStateNbt);
			}catch(BlockStateDeserializeException $e){
				//while not ideal, this is not a fatal error
				$errorMessage = "Upgrade error: " . $e->getMessage() . ", NBT: " . $blockStateNbt->toString();
				$blockDecodeErrors[$errorMessage][] = $i;
				$palette[] = $this->blockStateDeserializer->deserialize(GlobalBlockStateHandlers::getUnknownBlockStateData());
				continue;
			}
			try{
				$palette[] = $stateId = $this->blockStateDeserializer->deserialize($blockStateData);
				$length = $stream->getOffset() - $start;
				if($prefix !== null && $length >= $minCachedLength &&
					$length <= self::BLOCK_STATE_READ_MAX_BYTES &&
					$this->blockStateReadCacheSize < self::BLOCK_STATE_READ_MAX_ENTRIES &&
					count($this->blockStateReadCache[$prefix] ?? []) < self::BLOCK_STATE_READ_MAX_PER_PREFIX){
					$this->blockStateReadCache[$prefix][] = [substr($buffer, $start, $length), $stateId];
					++$this->blockStateReadCacheSize;
				}
			}catch(UnsupportedBlockStateException $e){
				$blockDecodeErrors[$e->getMessage()][] = $i;
				$palette[] = $this->blockStateDeserializer->deserialize(GlobalBlockStateHandlers::getUnknownBlockStateData());
			}catch(BlockStateDeserializeException $e){
				$errorMessage = "Deserialize error: " . $e->getMessage() . ", NBT: " . $blockStateNbt->toString();
				$blockDecodeErrors[$errorMessage][] = $i;
				$palette[] = $this->blockStateDeserializer->deserialize(GlobalBlockStateHandlers::getUnknownBlockStateData());
			}
		}

		if(count($blockDecodeErrors) > 0){
			$finalErrors = [];
			foreach(Utils::promoteKeys($blockDecodeErrors) as $errorMessage => $paletteOffsets){
				$finalErrors[] = "$errorMessage (palette offsets: " . implode(", ", $paletteOffsets) . ")";
			}
			$logger->error("Errors decoding blocks:\n - " . implode("\n - ", $finalErrors));
		}

		//TODO: exceptions
		return PalettedBlockArray::fromData($bitsPerBlock, $words, $palette);
	}

	private function serializeBlockPalette(BinaryStream $stream, PalettedBlockArray $blocks) : void{
		$stream->putByte($blocks->getBitsPerBlock() << 1);
		$stream->put($blocks->getWordArray());

		$palette = $blocks->getPalette();
		if($blocks->getBitsPerBlock() !== 0){
			$stream->putLInt(count($palette));
		}
		foreach($palette as $p){
			$bytes = $this->blockStateWriteCache[$p] ?? null;
			if($bytes === null){
				$root = new TreeRoot($this->blockStateSerializer->serialize($p)->toNbt());
				$bytes = function_exists('nbt_write') ?
					nbt_write($root, NBT_FORMAT_LITTLE_ENDIAN) :
					($this->nbtSerializer ??= new LittleEndianNbtSerializer())->write($root);
				// A subclass can replace its serializer at any time.
				if($this::class === self::class &&
					count($this->blockStateWriteCache) < self::BLOCK_STATE_WRITE_MAX_ENTRIES &&
					strlen($bytes) <= self::BLOCK_STATE_WRITE_MAX_BYTES){
					$this->blockStateWriteCache[$p] = $bytes;
				}
			}
			$stream->put($bytes);
		}
	}

	/**
	 * @throws CorruptedChunkException
	 */
	private static function getExpected3dBiomesCount(int $chunkVersion) : int{
		return match(true){
			$chunkVersion >= ChunkVersion::v1_18_30 => 24,
			$chunkVersion >= ChunkVersion::v1_18_0_25_beta => 25,
			$chunkVersion >= ChunkVersion::v1_18_0_24_beta => 32,
			$chunkVersion >= ChunkVersion::v1_18_0_22_beta => 65,
			$chunkVersion >= ChunkVersion::v1_17_40_20_beta_experimental_caves_cliffs => 32,
			default => throw new CorruptedChunkException("Chunk version $chunkVersion should not have 3D biomes")
		};
	}

	/**
	 * @throws CorruptedChunkException
	 */
	private static function deserializeBiomePalette(BinaryStream $stream, int $bitsPerBlock) : PalettedBlockArray{
		try{
			$words = $stream->get(PalettedBlockArray::getExpectedWordArraySize($bitsPerBlock));
		}catch(\InvalidArgumentException $e){
			throw new CorruptedChunkException("Failed to deserialize paletted biomes: " . $e->getMessage(), 0, $e);
		}
		$palette = [];
		$paletteSize = $bitsPerBlock === 0 ? 1 : $stream->getLInt();

		for($i = 0; $i < $paletteSize; ++$i){
			$palette[] = $stream->getLInt();
		}

		//TODO: exceptions
		return PalettedBlockArray::fromData($bitsPerBlock, $words, $palette);
	}

	private static function serializeBiomePalette(BinaryStream $stream, PalettedBlockArray $biomes) : void{
		$stream->putByte($biomes->getBitsPerBlock() << 1);
		$stream->put($biomes->getWordArray());

		$palette = $biomes->getPalette();
		if($biomes->getBitsPerBlock() !== 0){
			$stream->putLInt(count($palette));
		}
		foreach($palette as $p){
			$stream->putLInt($p);
		}
	}

	/**
	 * @throws CorruptedChunkException
	 * @return PalettedBlockArray[]
	 * @phpstan-return array<int, PalettedBlockArray>
	 */
	private static function deserialize3dBiomes(BinaryStream $stream, int $chunkVersion, \Logger $logger) : array{
		$previous = null;
		$result = [];
		$nextIndex = Chunk::MIN_SUBCHUNK_INDEX;

		$expectedCount = self::getExpected3dBiomesCount($chunkVersion);
		for($i = 0; $i < $expectedCount; ++$i){
			try{
				$bitsPerBlock = $stream->getByte() >> 1;
				if($bitsPerBlock === 127){
					if($previous === null){
						throw new CorruptedChunkException("Serialized biome palette $i has no previous palette to copy from");
					}
					$decoded = clone $previous;
				}else{
					$decoded = self::deserializeBiomePalette($stream, $bitsPerBlock);
				}
				$previous = $decoded;
				if($nextIndex <= Chunk::MAX_SUBCHUNK_INDEX){ //older versions wrote additional superfluous biome palettes
					$result[$nextIndex++] = $decoded;
				}elseif($stream->feof()){
					//not enough padding biome arrays for the given version - this is non-critical since we discard the excess anyway, but this should be logged
					$logger->error("Wrong number of 3D biome palettes for this chunk version: expected $expectedCount, but got " . ($i + 1) . " - this is not a problem, but may indicate a corrupted chunk");
					break;
				}
			}catch(BinaryDataException $e){
				throw new CorruptedChunkException("Failed to deserialize biome palette $i: " . $e->getMessage(), 0, $e);
			}
		}
		if(!$stream->feof()){
			//maybe bad output produced by a third-party conversion tool like Chunker
			$logger->error("Unexpected trailing data after 3D biomes data");
		}

		return $result;
	}

	/**
	 * @param SubChunk[] $subChunks
	 */
	private static function serialize3dBiomes(BinaryStream $stream, array $subChunks) : void{
		//TODO: the server-side min/max may not coincide with the world storage min/max - we may need additional logic to handle this
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; $y++){
			//TODO: is it worth trying to use the previous palette if it's the same as the current one? vanilla supports
			//this, but it's not clear if it's worth the effort to implement.
			self::serializeBiomePalette($stream, $subChunks[$y]->getBiomeArray());
		}
	}

	/**
	 * @phpstan-param-out int $x
	 * @phpstan-param-out int $y
	 * @phpstan-param-out int $z
	 */
	protected static function deserializeExtraDataKey(int $chunkVersion, int $key, ?int &$x, ?int &$y, ?int &$z) : void{
		if($chunkVersion >= ChunkVersion::v1_0_0){
			$x = ($key >> 12) & 0xf;
			$z = ($key >> 8) & 0xf;
			$y = $key & 0xff;
		}else{ //pre-1.0, 7 bits were used because the build height limit was lower
			$x = ($key >> 11) & 0xf;
			$z = ($key >> 7) & 0xf;
			$y = $key & 0x7f;
		}
	}

	/**
	 * @return PalettedBlockArray[]
	 */
	protected function deserializeLegacyExtraData(string $index, int $chunkVersion, \Logger $logger) : array{
		if(($extraRawData = $this->db->get($index . ChunkDataKey::LEGACY_BLOCK_EXTRA_DATA, $this->readOptions)) === false || $extraRawData === ""){
			return [];
		}

		/** @var PalettedBlockArray[] $extraDataLayers */
		$extraDataLayers = [];
		$binaryStream = new BinaryStream($extraRawData);
		$count = $binaryStream->getLInt();

		for($i = 0; $i < $count; ++$i){
			$key = $binaryStream->getLInt();
			$value = $binaryStream->getLShort();

			self::deserializeExtraDataKey($chunkVersion, $key, $x, $fullY, $z);

			$ySub = ($fullY >> SubChunk::COORD_BIT_SIZE);
			$y = $key & SubChunk::COORD_MASK;

			$blockId = $value & 0xff;
			$blockData = ($value >> 8) & 0xf;
			try{
				$blockStateData = $this->blockDataUpgrader->upgradeIntIdMeta($blockId, $blockData);
			}catch(BlockStateDeserializeException $e){
				//TODO: we could preserve this in case it's supported in the future, but this was historically only
				//used for grass anyway, so we probably don't need to care
				$logger->error("Failed to upgrade legacy extra block: " . $e->getMessage() . " ($blockId:$blockData)");
				continue;
			}
			//assume this won't throw
			$blockStateId = $this->blockStateDeserializer->deserialize($blockStateData);

			if(!isset($extraDataLayers[$ySub])){
				$extraDataLayers[$ySub] = new PalettedBlockArray(Block::EMPTY_STATE_ID);
			}
			$extraDataLayers[$ySub]->set($x, $y, $z, $blockStateId);
		}

		return $extraDataLayers;
	}

	private function readVersion(int $chunkX, int $chunkZ) : ?int{
		$index = self::chunkIndex($chunkX, $chunkZ);
		$chunkVersionRaw = $this->db->get($index . ChunkDataKey::NEW_VERSION, $this->readOptions);
		if($chunkVersionRaw === false){
			$chunkVersionRaw = $this->db->get($index . ChunkDataKey::OLD_VERSION, $this->readOptions);
			if($chunkVersionRaw === false){
				return null;
			}
		}

		return ord($chunkVersionRaw);
	}

	/**
	 * Deserializes terrain data stored in the 0.9 full-chunk format into subchunks.
	 *
	 * @return SubChunk[]
	 * @phpstan-return array<int, SubChunk>
	 * @throws CorruptedWorldException
	 */
	private function deserializeLegacyTerrainData(string $index, int $chunkVersion, \Logger $logger) : array{
		$convertedLegacyExtraData = $this->deserializeLegacyExtraData($index, $chunkVersion, $logger);

		$legacyTerrain = $this->db->get($index . ChunkDataKey::LEGACY_TERRAIN, $this->readOptions);
		if($legacyTerrain === false){
			throw new CorruptedChunkException("Missing expected LEGACY_TERRAIN tag for format version $chunkVersion");
		}
		$binaryStream = new BinaryStream($legacyTerrain);
		try{
			$fullIds = $binaryStream->get(32768);
			$fullData = $binaryStream->get(16384);
			$binaryStream->get(32768); //legacy light info, discard it
		}catch(BinaryDataException $e){
			throw new CorruptedChunkException($e->getMessage(), 0, $e);
		}

		try{
			$binaryStream->get(256); //heightmap, discard it
			/** @var int[] $unpackedBiomeArray */
			$unpackedBiomeArray = unpack("N*", $binaryStream->get(1024)); //unpack() will never fail here
			$biomes3d = ChunkUtils::extrapolate3DBiomes(ChunkUtils::convertBiomeColors(array_values($unpackedBiomeArray))); //never throws
		}catch(BinaryDataException $e){
			throw new CorruptedChunkException($e->getMessage(), 0, $e);
		}
		if(!$binaryStream->feof()){
			$logger->error("Unexpected trailing data in legacy terrain data");
		}

		$subChunks = [];
		for($yy = 0; $yy < 8; ++$yy){
			$storages = [$this->palettizeLegacySubChunkFromColumn($fullIds, $fullData, $yy, new \PrefixedLogger($logger, "Subchunk y=$yy"))];
			if(isset($convertedLegacyExtraData[$yy])){
				$storages[] = $convertedLegacyExtraData[$yy];
			}
			$subChunks[$yy] = new SubChunk(Block::EMPTY_STATE_ID, $storages, clone $biomes3d);
		}

		//make sure extrapolated biomes get filled in correctly
		for($yy = Chunk::MIN_SUBCHUNK_INDEX; $yy <= Chunk::MAX_SUBCHUNK_INDEX; ++$yy){
			if(!isset($subChunks[$yy])){
				$subChunks[$yy] = new SubChunk(Block::EMPTY_STATE_ID, [], clone $biomes3d);
			}
		}

		return $subChunks;
	}

	/**
	 * Deserializes a subchunk stored in the legacy non-paletted format used from 1.0 until 1.2.13.
	 */
	private function deserializeNonPalettedSubChunkData(BinaryStream $binaryStream, int $chunkVersion, ?PalettedBlockArray $convertedLegacyExtraData, PalettedBlockArray $biomePalette, \Logger $logger) : SubChunk{
		try{
			$blocks = $binaryStream->get(4096);
			$blockData = $binaryStream->get(2048);
		}catch(BinaryDataException $e){
			throw new CorruptedChunkException($e->getMessage(), 0, $e);
		}

		if($chunkVersion < ChunkVersion::v1_1_0){
			try{
				$binaryStream->get(4096); //legacy light info, discard it
				if(!$binaryStream->feof()){
					$logger->error("Unexpected trailing data in legacy subchunk data");
				}
			}catch(BinaryDataException $e){
				$logger->error("Failed to read legacy subchunk light info: " . $e->getMessage());
			}
		}

		$storages = [$this->palettizeLegacySubChunkXZY($blocks, $blockData, $logger)];
		if($convertedLegacyExtraData !== null){
			$storages[] = $convertedLegacyExtraData;
		}

		return new SubChunk(Block::EMPTY_STATE_ID, $storages, $biomePalette);
	}

	/**
	 * Deserializes subchunk data stored under a subchunk LevelDB key.
	 *
	 * @see ChunkDataKey::SUBCHUNK
	 * @throws CorruptedChunkException
	 */
	private function deserializeSubChunkData(BinaryStream $binaryStream, int $chunkVersion, int $subChunkVersion, ?PalettedBlockArray $convertedLegacyExtraData, PalettedBlockArray $biomePalette, \Logger $logger) : SubChunk{
		switch($subChunkVersion){
			case SubChunkVersion::CLASSIC:
			case SubChunkVersion::CLASSIC_BUG_2: //these are all identical to version 0, but vanilla respects these so we should also
			case SubChunkVersion::CLASSIC_BUG_3:
			case SubChunkVersion::CLASSIC_BUG_4:
			case SubChunkVersion::CLASSIC_BUG_5:
			case SubChunkVersion::CLASSIC_BUG_6:
			case SubChunkVersion::CLASSIC_BUG_7:
				return $this->deserializeNonPalettedSubChunkData($binaryStream, $chunkVersion, $convertedLegacyExtraData, $biomePalette, $logger);
			case SubChunkVersion::PALETTED_SINGLE:
				$storages = [$this->deserializeBlockPalette($binaryStream, $logger)];
				if($convertedLegacyExtraData !== null){
					$storages[] = $convertedLegacyExtraData;
				}
				return new SubChunk(Block::EMPTY_STATE_ID, $storages, $biomePalette);
			case SubChunkVersion::PALETTED_MULTI:
			case SubChunkVersion::PALETTED_MULTI_WITH_OFFSET:
				//legacy extradata layers intentionally ignored because they aren't supposed to exist in v8

				$storageCount = $binaryStream->getByte();
				if($subChunkVersion >= SubChunkVersion::PALETTED_MULTI_WITH_OFFSET){
					//height ignored; this seems pointless since this is already in the key anyway
					$binaryStream->getByte();
				}

				$storages = [];
				for($k = 0; $k < $storageCount; ++$k){
					// Subclasses may override deserializeBlockPalette().
					$storages[] = $this::class === self::class &&
						$chunkVersion === self::CURRENT_LEVEL_CHUNK_VERSION && $subChunkVersion === self::CURRENT_LEVEL_SUBCHUNK_VERSION ?
						$this->decodeBlockPalette($binaryStream, $logger, true) :
						$this->deserializeBlockPalette($binaryStream, $logger);
				}
				return new SubChunk(Block::EMPTY_STATE_ID, $storages, $biomePalette);
			default:
				//this should never happen - an unsupported chunk appearing in a supported world is a sign of corruption
				throw new CorruptedChunkException("don't know how to decode LevelDB subchunk format version $subChunkVersion");
		}
	}

	private static function hasOffsetCavesAndCliffsSubChunks(int $chunkVersion) : bool{
		return $chunkVersion >= ChunkVersion::v1_16_220_50_unused && $chunkVersion <= ChunkVersion::v1_16_230_50_unused;
	}

	/**
	 * Deserializes any subchunks stored under subchunk LevelDB keys, upgrading them to the current format if necessary.
	 *
	 * @param PalettedBlockArray[] $convertedLegacyExtraData
	 * @param PalettedBlockArray[] $biomeArrays
	 *
	 * @phpstan-param array<int, PalettedBlockArray> $convertedLegacyExtraData
	 * @phpstan-param array<int, PalettedBlockArray> $biomeArrays
	 * @phpstan-param-out bool                       $hasBeenUpgraded
	 *
	 * @return SubChunk[]
	 * @phpstan-return array<int, SubChunk>
	 */
	private function deserializeAllSubChunkData(string $index, int $chunkVersion, bool &$hasBeenUpgraded, array $convertedLegacyExtraData, array $biomeArrays, \Logger $logger) : array{
		$subChunks = [];

		$subChunkKeyOffset = self::hasOffsetCavesAndCliffsSubChunks($chunkVersion) ? self::CAVES_CLIFFS_EXPERIMENTAL_SUBCHUNK_KEY_OFFSET : 0;
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; ++$y){
			if(($data = $this->db->get($index . ChunkDataKey::SUBCHUNK . chr(($y + $subChunkKeyOffset) & 0xff), $this->readOptions)) === false){
				$subChunks[$y] = new SubChunk(Block::EMPTY_STATE_ID, [], $biomeArrays[$y]);
				continue;
			}

			$binaryStream = new BinaryStream($data);
			if($binaryStream->feof()){
				throw new CorruptedChunkException("Unexpected empty data for subchunk $y");
			}
			$subChunkVersion = $binaryStream->getByte();
			if($subChunkVersion < self::CURRENT_LEVEL_SUBCHUNK_VERSION){
				$hasBeenUpgraded = true;
			}

			$subChunks[$y] = $this->deserializeSubChunkData(
				$binaryStream,
				$chunkVersion,
				$subChunkVersion,
				$convertedLegacyExtraData[$y] ?? null,
				$biomeArrays[$y],
				new \PrefixedLogger($logger, "Subchunk y=$y v$subChunkVersion")
			);
			if(self::restoreAquaticPlantWater($subChunks[$y])){
				$hasBeenUpgraded = true;
			}
		}

		return $subChunks;
	}

	/** Older PocketMine worlds stored kelp and seagrass in place of their water source. */
	private static function restoreAquaticPlantWater(SubChunk $section) : bool{
		$baseLayer = $section->getBlockLayersReadOnly()[0] ?? null;
		if($baseLayer === null){
			return false;
		}
		$plants = [];
		foreach($baseLayer->getPalette() as $state){
			$type = $state >> Block::INTERNAL_STATE_DATA_BITS;
			if($type === BlockTypeIds::KELP || $type === BlockTypeIds::SEAGRASS){
				$plants[$state] = true;
			}
		}
		if($plants === []){
			return false;
		}
		$water = VanillaBlocks::WATER()->setStill()->getStateId();
		$empty = $section->getEmptyBlockId();
		$restored = false;
		for($x = 0; $x < SubChunk::EDGE_LENGTH; ++$x){
			for($z = 0; $z < SubChunk::EDGE_LENGTH; ++$z){
				for($y = 0; $y < SubChunk::EDGE_LENGTH; ++$y){
					if(isset($plants[$baseLayer->get($x, $y, $z)]) && $section->getExtraBlockStateId($x, $y, $z) === $empty){
						$section->setExtraBlockStateId($x, $y, $z, $water);
						$restored = true;
					}
				}
			}
		}
		return $restored;
	}

	/**
	 * Deserializes any available biome data into an array of paletted biomes. Old 2D biomes are extrapolated to 3D.
	 *
	 * @return PalettedBlockArray[]
	 * @phpstan-return array<int, PalettedBlockArray>
	 */
	private function deserializeBiomeData(string $index, int $chunkVersion, \Logger $logger) : array{
		$biomeArrays = [];
		if(($maps2d = $this->db->get($index . ChunkDataKey::HEIGHTMAP_AND_2D_BIOMES, $this->readOptions)) !== false){
			$binaryStream = new BinaryStream($maps2d);

			try{
				$binaryStream->get(512); //heightmap, discard it
				$biomes3d = ChunkUtils::extrapolate3DBiomes($binaryStream->get(256)); //never throws
				if(!$binaryStream->feof()){
					$logger->error("Unexpected trailing data after 2D biome data");
				}
			}catch(BinaryDataException $e){
				throw new CorruptedChunkException($e->getMessage(), 0, $e);
			}
			for($i = Chunk::MIN_SUBCHUNK_INDEX; $i <= Chunk::MAX_SUBCHUNK_INDEX; ++$i){
				$biomeArrays[$i] = clone $biomes3d;
			}
		}elseif(($maps3d = $this->db->get($index . ChunkDataKey::HEIGHTMAP_AND_3D_BIOMES, $this->readOptions)) !== false){
			$binaryStream = new BinaryStream($maps3d);

			try{
				$binaryStream->get(512);
				$biomeArrays = self::deserialize3dBiomes($binaryStream, $chunkVersion, $logger);
			}catch(BinaryDataException $e){
				throw new CorruptedChunkException($e->getMessage(), 0, $e);
			}
		}else{
			$logger->error("Missing biome data, using default ocean biome");
			for($i = Chunk::MIN_SUBCHUNK_INDEX; $i <= Chunk::MAX_SUBCHUNK_INDEX; ++$i){
				$biomeArrays[$i] = new PalettedBlockArray(BiomeIds::OCEAN); //polyfill
			}
		}

		return $biomeArrays;
	}

	/**
	 * @throws CorruptedChunkException
	 */
	public function loadChunk(int $chunkX, int $chunkZ) : ?LoadedChunkData{
		$index = LevelDB::chunkIndex($chunkX, $chunkZ);

		//no need to wait for the writes of other chunks, unless external code can write to the database too
		$this->readOptions = $this->supportsBackgroundReads && $this->savedEmptyTags !== null && !isset($this->pendingWrites[$index]) ?
			["fill_cache" => true, "wait_async" => false] :
			["fill_cache" => true]; //the extension doesn't cache blocks by default if any options are given
		$chunkVersion = $this->readVersion($chunkX, $chunkZ);
		if($chunkVersion === null){
			//TODO: this might be a slightly-corrupted chunk with a missing version field
			return null;
		}

		//TODO: read PM_DATA_VERSION - we'll need it to fix up old chunks

		$logger = new \PrefixedLogger($this->logger, "Loading chunk x=$chunkX z=$chunkZ v$chunkVersion");

		$hasBeenUpgraded = $chunkVersion < self::CURRENT_LEVEL_CHUNK_VERSION;

		switch($chunkVersion){
			case ChunkVersion::v1_21_120: //TODO: ???
			case ChunkVersion::v1_21_40:
				//TODO: BiomeStates became shorts instead of bytes
			case ChunkVersion::v1_18_30:
			case ChunkVersion::v1_18_0_25_beta:
			case ChunkVersion::v1_18_0_24_unused:
			case ChunkVersion::v1_18_0_24_beta:
			case ChunkVersion::v1_18_0_22_unused:
			case ChunkVersion::v1_18_0_22_beta:
			case ChunkVersion::v1_18_0_20_unused:
			case ChunkVersion::v1_18_0_20_beta:
			case ChunkVersion::v1_17_40_unused:
			case ChunkVersion::v1_17_40_20_beta_experimental_caves_cliffs:
			case ChunkVersion::v1_17_30_25_unused:
			case ChunkVersion::v1_17_30_25_beta_experimental_caves_cliffs:
			case ChunkVersion::v1_17_30_23_unused:
			case ChunkVersion::v1_17_30_23_beta_experimental_caves_cliffs:
			case ChunkVersion::v1_16_230_50_unused:
			case ChunkVersion::v1_16_230_50_beta_experimental_caves_cliffs:
			case ChunkVersion::v1_16_220_50_unused:
			case ChunkVersion::v1_16_220_50_beta_experimental_caves_cliffs:
			case ChunkVersion::v1_16_210:
			case ChunkVersion::v1_16_100_57_beta:
			case ChunkVersion::v1_16_100_52_beta:
			case ChunkVersion::v1_16_0:
			case ChunkVersion::v1_16_0_51_beta:
				//TODO: check walls
			case ChunkVersion::v1_12_0_unused2:
			case ChunkVersion::v1_12_0_unused1:
			case ChunkVersion::v1_12_0_4_beta:
			case ChunkVersion::v1_11_1:
			case ChunkVersion::v1_11_0_4_beta:
			case ChunkVersion::v1_11_0_3_beta:
			case ChunkVersion::v1_11_0_1_beta:
			case ChunkVersion::v1_9_0:
			case ChunkVersion::v1_8_0:
			case ChunkVersion::v1_2_13:
			case ChunkVersion::v1_2_0:
			case ChunkVersion::v1_2_0_2_beta:
			case ChunkVersion::v1_1_0_converted_from_console:
			case ChunkVersion::v1_1_0:
				//TODO: check beds
			case ChunkVersion::v1_0_0:
				$convertedLegacyExtraData = $this->deserializeLegacyExtraData($index, $chunkVersion, $logger);
				$biomeArrays = $this->deserializeBiomeData($index, $chunkVersion, $logger);
				$subChunks = $this->deserializeAllSubChunkData($index, $chunkVersion, $hasBeenUpgraded, $convertedLegacyExtraData, $biomeArrays, $logger);
				break;
			case ChunkVersion::v0_9_5:
			case ChunkVersion::v0_9_2:
			case ChunkVersion::v0_9_0:
				$subChunks = $this->deserializeLegacyTerrainData($index, $chunkVersion, $logger);
				break;
			default:
				throw new CorruptedChunkException("don't know how to decode chunk format version $chunkVersion");
		}

		$useNativeNbt = function_exists('nbt_read_multiple');
		$nbt = $useNativeNbt ? null : ($this->nbtSerializer ??= new LittleEndianNbtSerializer());

		$entities = [];
		if(($entityData = $this->db->get($index . ChunkDataKey::ENTITIES, $this->readOptions)) !== false && $entityData !== ""){
			try{
				$roots = $nbt !== null ? $nbt->readMultiple($entityData) : nbt_read_multiple($entityData, NBT_FORMAT_LITTLE_ENDIAN);
				$entities = array_map(fn(TreeRoot $root) => $root->mustGetCompoundTag(), $roots);
			}catch(NbtDataException $e){
				throw new CorruptedChunkException($e->getMessage(), 0, $e);
			}
		}

		$tiles = [];
		if(($tileData = $this->db->get($index . ChunkDataKey::BLOCK_ENTITIES, $this->readOptions)) !== false && $tileData !== ""){
			try{
				$roots = $nbt !== null ? $nbt->readMultiple($tileData) : nbt_read_multiple($tileData, NBT_FORMAT_LITTLE_ENDIAN);
				$tiles = array_map(fn(TreeRoot $root) => $root->mustGetCompoundTag(), $roots);
			}catch(NbtDataException $e){
				throw new CorruptedChunkException($e->getMessage(), 0, $e);
			}
		}

		$finalisationChr = $this->db->get($index . ChunkDataKey::FINALIZATION, $this->readOptions);
		if($finalisationChr !== false){
			$finalisation = ord($finalisationChr);
			$terrainPopulated = $finalisation === self::FINALISATION_DONE;
		}else{ //older versions didn't have this tag
			$terrainPopulated = true;
		}

		//TODO: tile ticks, biome states (?)

		return new LoadedChunkData(
			data: new ChunkData($subChunks, $terrainPopulated, $entities, $tiles),
			upgraded: $hasBeenUpgraded,
			fixerFlags: LoadedChunkData::FIXER_FLAG_ALL //TODO: fill this by version rather than just setting all flags
		);
	}

	/** @internal Only for clean chunks with no tiles or entities. */
	public function canSkipEmptyChunkSave(int $chunkX, int $chunkZ, bool $populated) : bool{
		$index = self::chunkIndex($chunkX, $chunkZ);
		return !isset($this->pendingWrites[$index]) && ($this->savedEmptyTags[$index] ?? null) === $populated;
	}

	/** @internal Free admission slots as the active area moves. This must not forget outstanding writes. */
	public function forgetEmptyChunkSave(int $chunkX, int $chunkZ) : void{
		unset($this->savedEmptyTags[self::chunkIndex($chunkX, $chunkZ)]);
	}

	public function saveChunk(int $chunkX, int $chunkZ, ChunkData $chunkData, int $dirtyFlags) : void{
		$index = LevelDB::chunkIndex($chunkX, $chunkZ);

		$emptyTags = $chunkData->getTileNBT() === [] && $chunkData->getEntityNBT() === [];
		if($dirtyFlags === 0 && $emptyTags && ($this->savedEmptyTags[$index] ?? null) === $chunkData->isPopulated()){
			return;
		}

		$write = new \LevelDBWriteBatch();

		$write->put($index . ChunkDataKey::NEW_VERSION, chr(self::CURRENT_LEVEL_CHUNK_VERSION));
		$write->put($index . ChunkDataKey::PM_DATA_VERSION, Binary::writeLLong(VersionInfo::WORLD_DATA_VERSION));

		$subChunks = $chunkData->getSubChunks();

		if(($dirtyFlags & Chunk::DIRTY_FLAG_BLOCKS) !== 0){
			//external code may have changed the stored data, so skip nothing if it has access to the database
			foreach($this->savedEmptyTags !== null ? $chunkData->getUnsavedSubChunks() : $subChunks as $y => $subChunk){
				$key = $index . ChunkDataKey::SUBCHUNK . chr($y & 0xff);
				if($subChunk->isEmptyAuthoritative()){
					$write->delete($key);
				}else{
					$subStream = new BinaryStream();
					$subStream->putByte(self::CURRENT_LEVEL_SUBCHUNK_VERSION);

					$layers = $subChunk->getBlockLayersReadOnly();
					$subStream->putByte(count($layers));
					foreach($layers as $blocks){
						$this->serializeBlockPalette($subStream, $blocks);
					}

					$write->put($key, $subStream->getBuffer());
				}
			}
		}

		if(($dirtyFlags & Chunk::DIRTY_FLAG_BIOMES) !== 0){
			$write->delete($index . ChunkDataKey::HEIGHTMAP_AND_2D_BIOMES);
			$stream = new BinaryStream();
			$stream->put(str_repeat("\x00", 512)); //fake heightmap
			self::serialize3dBiomes($stream, $subChunks);
			$write->put($index . ChunkDataKey::HEIGHTMAP_AND_3D_BIOMES, $stream->getBuffer());
		}

		//TODO: use this properly
		$write->put($index . ChunkDataKey::FINALIZATION, chr($chunkData->isPopulated() ? self::FINALISATION_DONE : self::FINALISATION_NEEDS_POPULATION));

		$this->writeTags($chunkData->getTileNBT(), $index . ChunkDataKey::BLOCK_ENTITIES, $write);
		$this->writeTags($chunkData->getEntityNBT(), $index . ChunkDataKey::ENTITIES, $write);

		$write->delete($index . ChunkDataKey::HEIGHTMAP_AND_2D_BIOME_COLORS);
		$write->delete($index . ChunkDataKey::LEGACY_TERRAIN);

		unset($this->savedEmptyTags[$index]);
		if($this->supportsAsyncWrite){
			$this->pendingWrites[$index] = true;
			try{
				// @phpstan-ignore method.notFound
				$this->db->writeAsync($write, [], true);
			}catch(\LevelDBException $e){
				if($this->savedEmptyTags !== null){
					$this->savedEmptyTags = [];
				}
				throw $e;
			}
		}else{
			$this->db->write($write);
		}
		// Resetting the table here turns every entry into a miss on cyclic scans just above the limit.
		if($this->savedEmptyTags !== null && $emptyTags && count($this->savedEmptyTags) < self::EMPTY_TAG_CACHE_LIMIT){
			$this->savedEmptyTags[$index] = $chunkData->isPopulated();
		}
	}

	/**
	 * @param CompoundTag[] $targets
	 */
	private function writeTags(array $targets, string $index, \LevelDBWriteBatch $write) : void{
		if(count($targets) > 0){
			$roots = array_map(fn(CompoundTag $tag) => new TreeRoot($tag), $targets);
			$encoded = function_exists('nbt_write_multiple') ?
				nbt_write_multiple($roots, NBT_FORMAT_LITTLE_ENDIAN) :
				($this->nbtSerializer ??= new LittleEndianNbtSerializer())->writeMultiple($roots);
			$write->put($index, $encoded);
		}else{
			$write->delete($index);
		}
	}

	public function getDatabase() : \LevelDB{
		// External writers can retain this handle and invalidate any cached state.
		$this->savedEmptyTags = null;
		return $this->db;
	}

	public static function chunkIndex(int $chunkX, int $chunkZ) : string{
		return Binary::writeLInt($chunkX) . Binary::writeLInt($chunkZ);
	}

	public function doGarbageCollection() : void{

	}

	/**
	 * Reads chunks from the disk into the LevelDB cache in the background, so that loading them later doesn't have to
	 * wait for the disk. This is only a hint and never changes what {@link self::loadChunk()} returns.
	 * @internal
	 *
	 * @param int[][] $chunks
	 * @phpstan-param list<array{int, int}> $chunks
	 */
	public function prefetchChunks(array $chunks) : void{
		if($this->supportsBackgroundReads && count($chunks) > 0){
			// @phpstan-ignore method.notFound
			$this->db->prefetchAsync(array_map(static fn(array $chunk) => self::chunkIndex($chunk[0], $chunk[1]), $chunks));
		}
	}

	/**
	 * Returns whether everything given to {@link self::saveChunk()} has been written.
	 * @internal
	 *
	 * @param bool $wait false to return immediately if there are unfinished writes
	 * @throws \LevelDBException if any of the writes failed
	 */
	public function flushAsyncWrites(bool $wait = true) : bool{
		if($this->supportsAsyncWrite){
			try{
				if($wait || !$this->supportsBackgroundReads){
					// @phpstan-ignore method.notFound
					$this->db->flushAsync();
				}elseif(!$this->db->flushAsync(false)){ // @phpstan-ignore method.notFound
					return false;
				}
			}catch(\LevelDBException $e){
				if($this->savedEmptyTags !== null){
					$this->savedEmptyTags = [];
				}
				throw $e;
			}
			$this->pendingWrites = [];
		}
		return true;
	}

	public function close() : void{
		try{
			$this->flushAsyncWrites();
		}finally{
			unset($this->db);
		}
	}

	public function getAllChunks(bool $skipCorrupted = false, ?\Logger $logger = null) : \Generator{
		foreach($this->db->getIterator() as $key => $_){
			if(strlen($key) === 9 && ($key[8] === ChunkDataKey::NEW_VERSION || $key[8] === ChunkDataKey::OLD_VERSION)){
				$chunkX = Binary::readLInt(substr($key, 0, 4));
				$chunkZ = Binary::readLInt(substr($key, 4, 4));
				try{
					if(($chunk = $this->loadChunk($chunkX, $chunkZ)) !== null){
						yield [$chunkX, $chunkZ] => $chunk;
					}
				}catch(CorruptedChunkException $e){
					if(!$skipCorrupted){
						throw $e;
					}
					if($logger !== null){
						$logger->error("Skipped corrupted chunk $chunkX $chunkZ (" . $e->getMessage() . ")");
					}
				}
			}
		}
	}

	public function calculateChunkCount() : int{
		$count = 0;
		foreach($this->db->getIterator() as $key => $_){
			if(strlen($key) === 9 && ($key[8] === ChunkDataKey::NEW_VERSION || $key[8] === ChunkDataKey::OLD_VERSION)){
				$count++;
			}
		}
		return $count;
	}
}
