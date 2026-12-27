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

namespace pocketmine\network\mcpe;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\lang\Language;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\encryption\EncryptionContext;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\player\PlayerInfo;
use pocketmine\promise\PromiseResolver;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\utils\ObjectSet;
use pocketmine\utils\Random;
use function count;
use function function_exists;
use function max;
use function packetbatch_decode;
use function random_bytes;
use function str_repeat;
use function substr;

#[RequiresPhpExtension('packetbatch')]
final class NativePacketBatchTest extends TestCase{

	public function testBroadcastPreservesPendingPackets() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$firstSent = $secondSent = [];
		$first = self::session($compressor, null, $firstSent);
		$second = self::session($compressor, null, $secondSent);
		$first->addToSendBuffer("a");
		$packet = SetTimePacket::create(42);
		$writer = new ByteBufferWriter();
		$packet->encode($writer);
		$data = $writer->getData();
		$server = (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor();
		(new StandardPacketBroadcaster($server))->broadcastPackets([$first, $second], [$packet, $packet]);
		NetworkSession::flushSendBuffers([$first, $second]);
		$writer->clear();
		PacketBatch::encodeRaw($writer, [$data, $data]);
		$framed = $writer->getData();
		self::assertSame(["\xff\x01a" . $framed], $firstSent);
		self::assertSame(["\xff" . $framed], $secondSent);
	}

	public function testSharedBatchIsSentAfterPendingPackets() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 1, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$sent = $sessions = [];
		for($i = 0; $i < 3; ++$i){
			$sent[$i] = [];
			$sessions[$i] = self::session($compressor, null, $sent[$i]);
			if($i !== 2){
				$sessions[$i]->addToSendBuffer("pending$i");
			}
		}
		$packet = SetTimePacket::create(42);
		$writer = new ByteBufferWriter();
		$packet->encode($writer);
		$shared = $writer->getData();
		(new StandardPacketBroadcaster((new \ReflectionClass(Server::class))->newInstanceWithoutConstructor()))->broadcastPackets($sessions, [$packet]);

		$received = [];
		foreach($sent as $i => $payloads){
			foreach($payloads as $payload){
				foreach(PacketBatch::decodeRaw(new ByteBufferReader($compressor->decompress(substr($payload, 1)))) as $buffer){
					$received[$i][] = $buffer;
				}
			}
		}
		self::assertSame([["pending0", $shared], ["pending1", $shared], [$shared]], $received);
	}

	private static function phpEncryption(string $key) : EncryptionContext{
		return new EncryptionContext($key, "AES-256-CTR", substr($key, 0, 12) . "\x00\x00\x00\x02");
	}

	/**
	 * Creates a session which has finished logging in, without a real server or client.
	 *
	 * @param string[] $sent
	 */
	private static function session(ZlibCompressor $compressor, ?EncryptionContext $cipher, array &$sent) : NetworkSession{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		$server = (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(Server::class, "networkCompressionAsync"))->setValue($server, false);
		$sender = new class($sent) implements PacketSender{
			/**
			 * @param string[] $sent
			 * @phpstan-ignore property.onlyWritten (reference to the caller's array)
			 */
			public function __construct(private array &$sent){}

			public function send(string $payload, bool $immediate, ?int $receiptId) : void{
				$this->sent[] = $payload;
			}

			public function close(string $reason = "unknown reason") : void{}
		};
		foreach([
			"server" => $server,
			"compressor" => $compressor,
			"cipher" => $cipher,
			"sender" => $sender,
			"info" => (new \ReflectionClass(PlayerInfo::class))->newInstanceWithoutConstructor(),
			"compressedQueue" => new \SplQueue(),
			"enableCompression" => true,
			"forceAsyncCompression" => false
		] as $name => $value){
			(new \ReflectionProperty(NetworkSession::class, $name))->setValue($session, $value);
		}
		return $session;
	}

	public function testSameAsPhp() : void{
		Timings::init();
		$random = new Random(98765);
		foreach([[6, 256], [1, 0], [7, null], [0, 100]] as [$level, $threshold]){
			$compressor = new ZlibCompressor($level, $threshold, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
			$phpSent = $nativeSent = $php = $native = [];
			for($i = 0; $i < 12; ++$i){
				$key = random_bytes(32);
				$phpSent[$i] = $nativeSent[$i] = [];
				$php[$i] = self::session($compressor, $i === 0 ? null : self::phpEncryption($key), $phpSent[$i]);
				$native[$i] = self::session($compressor, $i === 0 ? null : EncryptionContext::fakeGCM($key), $nativeSent[$i]);
			}

			for($tick = 0; $tick < 20; ++$tick){
				$packets = [];
				for($i = 0, $count = $random->nextBoundedInt(30); $i < $count; ++$i){
					$packets[] = match($random->nextBoundedInt(4)){
						0 => "",
						1 => str_repeat("abc", $random->nextBoundedInt(8000)),
						default => random_bytes(max(1, $random->nextRange(1, 200)))
					};
				}
				foreach($php as $i => $session){
					foreach($packets as $k => $packet){
						if($i < 3 || $k % $i !== 0){ //some sessions get the same packets, others don't
							$session->addToSendBuffer($packet);
							$native[$i]->addToSendBuffer($packet);
						}
					}
					if($tick % 4 === 0){ //chunks are encrypted by the same context, but outside of the batch
						$session->queueCompressed("\x00chunk");
						$native[$i]->queueCompressed("\x00chunk");
						$session->addToSendBuffer("after chunk");
						$native[$i]->addToSendBuffer("after chunk");
					}
					(new \ReflectionMethod($session, "flushGamePacketQueue"))->invoke($session);
				}
				NetworkSession::flushSendBuffers($native);
			}
			self::assertGreaterThan(0, count($phpSent[5]));
			self::assertTrue($phpSent === $nativeSent, "Different payloads for level $level");
		}
	}

	public function testWaitsForPendingChunk() : void{
		Timings::init();
		$sent = [];
		$session = self::session(new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE), null, $sent);
		$chunk = new CompressBatchPromise();
		$session->queueCompressed($chunk);
		$session->addToSendBuffer("x");
		NetworkSession::flushSendBuffers([$session]);
		self::assertSame([], $sent, "Packets must not overtake a chunk that is still being compressed");
		$chunk->resolve("\x00chunk");
		self::assertSame(["\x00chunk", "\xff\x01x"], $sent); //@phpstan-ignore staticMethod.impossibleType (modified by reference)
	}

	public function testAsyncThresholdIncludesPacketsAppendedDuringFlush() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$sent = [];
		$session = self::session($compressor, null, $sent);
		$server = $this->createMock(Server::class);
		$server->method("isNetworkCompressionAsync")->willReturn(true);
		$server->method("getNetworkCompressionAsyncThreshold")->willReturn(12);
		$server->expects(self::once())->method("prepareBatch")
			->with("\x01b\x01c", $compressor, null)
			->willReturn("\xff\x01b\x01c");
		(new \ReflectionProperty(NetworkSession::class, "server"))->setValue($session, $server);
		$sender = $this->createMock(PacketSender::class);
		$sender->method("send")->willReturnCallback(static function(string $payload) use ($session, &$sent) : void{
			$sent[] = $payload;
			if($payload === "\x00pending"){
				$session->addToSendBuffer("c");
			}
		});
		(new \ReflectionProperty(NetworkSession::class, "sender"))->setValue($session, $sender);

		$session->addToSendBuffer("a");
		NetworkSession::flushSendBuffers([$session]);

		// The pending payload's transport callback appends a packet, taking the upper bound from 6 to 12.
		(new \ReflectionProperty(NetworkSession::class, "encodedPayload"))->setValue($session, ["\x00pending", []]);
		$session->addToSendBuffer("b");
		NetworkSession::flushSendBuffers([$session]);

		$session->addToSendBuffer("d");
		NetworkSession::flushSendBuffers([$session]);

		self::assertSame(["\xff\x01a", "\x00pending", "\xff\x01b\x01c", "\xff\x01d"], $sent);
	}

	/**
	 * Sending can disconnect a player, which immediately sends packets to other players.
	 */
	public function testOrderWithReentrantSend() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$key = random_bytes(32);
		$sent = $ignored = [];
		$second = self::session($compressor, EncryptionContext::fakeGCM($key), $sent);
		$first = self::session($compressor, null, $ignored);
		self::prepareReentrantSend($first, $second);
		NetworkSession::flushSendBuffers([$first, $second]);

		$expected = self::phpEncryption($key);
		self::assertSame([$expected->encrypt("\xff\x01b"), $expected->encrypt("\x00immediate")], $sent);
	}

	public function testReentrantSendAcrossCompressors() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$sent = $ignored = [];
		$second = self::session($compressor, null, $sent);
		$first = self::session(clone $compressor, null, $ignored);
		self::prepareReentrantSend($first, $second);
		NetworkSession::flushSendBuffers([$first, $second]);

		self::assertSame(["\xff\x01b", "\x00immediate"], $sent);
	}

	public function testReentrantSendFromPhpFallback() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$sent = $ignored = [];
		$second = self::session($compressor, null, $sent);
		$first = self::session($compressor, null, $ignored);
		(new \ReflectionProperty($first, "enableCompression"))->setValue($first, false);
		self::prepareReentrantSend($first, $second);
		NetworkSession::flushSendBuffers([$second, $first]);

		self::assertSame(["\xff\x01b", "\x00immediate"], $sent);
	}

	public function testPendingPayloadCanAppendToEarlierSessionInSameBatch() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$firstSent = $secondSent = [];
		$first = self::session($compressor, null, $firstSent);
		$second = self::session($compressor, null, $secondSent);
		$sender = $this->createMock(PacketSender::class);
		$sender->method("send")->willReturnCallback(static function(string $payload) use ($first, &$secondSent) : void{
			$secondSent[] = $payload;
			if($payload === "\xff\x01p"){
				$first->addToSendBuffer("c");
			}
		});
		(new \ReflectionProperty(NetworkSession::class, "sender"))->setValue($second, $sender);
		(new \ReflectionProperty(NetworkSession::class, "encodedPayload"))->setValue($second, ["\xff\x01p", []]);

		$first->addToSendBuffer("a");
		$second->addToSendBuffer("b");
		NetworkSession::flushSendBuffers([$first, $second]);

		self::assertSame(["\xff\x01a\x01c"], $firstSent);
		self::assertSame(["\xff\x01p", "\xff\x01b"], $secondSent);
	}

	public function testPendingPayloadSurvivesReentrantAppendToEmptyBuffer() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$firstSent = $secondSent = [];
		$first = self::session($compressor, null, $firstSent);
		$second = self::session($compressor, null, $secondSent);
		$sender = $this->createMock(PacketSender::class);
		$sender->method("send")->willReturnCallback(static function(string $payload) use ($first, &$secondSent) : void{
			$secondSent[] = $payload;
			if($payload === "\xff\x01q"){
				$first->addToSendBuffer("a");
			}
		});
		(new \ReflectionProperty(NetworkSession::class, "sender"))->setValue($second, $sender);
		$encodedPayload = new \ReflectionProperty(NetworkSession::class, "encodedPayload");
		$encodedPayload->setValue($first, ["\xff\x01p", []]);
		$encodedPayload->setValue($second, ["\xff\x01q", []]);
		$second->addToSendBuffer("b");

		NetworkSession::flushSendBuffers([$first, $second]);

		self::assertSame(["\xff\x01p", "\xff\x01a"], $firstSent);
		self::assertSame(["\xff\x01q", "\xff\x01b"], $secondSent);
	}

	private static function prepareReentrantSend(NetworkSession $first, NetworkSession $second) : void{
		(new \ReflectionProperty($first, "sender"))->setValue($first, new class($second) implements PacketSender{
			public function __construct(private NetworkSession $other){}

			public function send(string $payload, bool $immediate, ?int $receiptId) : void{
				$this->other->queueCompressed("\x00immediate");
			}

			public function close(string $reason = "unknown reason") : void{}
		});
		$first->addToSendBuffer("a");
		$second->addToSendBuffer("b");
	}

	public function testReentrantDisconnectRejectsEncodedAckPromises() : void{
		Timings::init();
		$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$sent = $ignored = [];
		$second = self::session($compressor, null, $sent);
		(new \ReflectionProperty(NetworkSession::class, "disposeHooks"))->setValue($second, new ObjectSet());
		(new \ReflectionProperty(NetworkSession::class, "logger"))->setValue($second, new \PrefixedLogger(new \SimpleLogger(), "test"));
		$secondServer = (new \ReflectionProperty(NetworkSession::class, "server"))->getValue($second);
		self::assertInstanceOf(Server::class, $secondServer);
		(new \ReflectionProperty(Server::class, "language"))->setValue($secondServer, new Language("eng"));

		$ackRejected = false;
		$resolver = new PromiseResolver();
		$resolver->getPromise()->onCompletion(
			static function() : void{},
			static function() use (&$ackRejected) : void{ $ackRejected = true; }
		);
		(new \ReflectionProperty(NetworkSession::class, "sendBufferAckPromises"))->setValue($second, [$resolver]);

		$first = self::session($compressor, null, $ignored);
		(new \ReflectionProperty($first, "sender"))->setValue($first, new class($second) implements PacketSender{
			public function __construct(private NetworkSession $other){}

			public function send(string $payload, bool $immediate, ?int $receiptId) : void{
				$this->other->onClientDisconnect("closed mid-flush");
			}

			public function close(string $reason = "unknown reason") : void{}
		});
		$first->addToSendBuffer("a");
		$second->addToSendBuffer("b");
		NetworkSession::flushSendBuffers([$first, $second]);

		self::assertTrue($ackRejected, "Ack promise for a session disconnected mid-flush must be rejected");
		self::assertSame([], $sent, "Disconnected session must not receive payload after disconnect");
	}

	public function testEncryptorCannotBeCloned() : void{
		self::assertFalse((new \ReflectionClass(\PacketBatchEncryptor::class))->isCloneable());
	}

	public function testNativeDecryptAndPacketBatchDecodeMatchesPhp() : void{
		if(!function_exists('packetbatch_decode')){
			self::markTestSkipped("packetbatch_decode requires ext-packetbatch >= 0.3.0");
		}
		self::assertFalse((new \ReflectionClass(\PacketBatchDecryptor::class))->isCloneable());

		$key = random_bytes(32);
		$phpSender = self::phpEncryption($key);
		$nativeReceiver = EncryptionContext::fakeGCM($key);
		$decryptor = $nativeReceiver->getNativeDecryptor();
		self::assertNotNull($decryptor);

		$compressor = new ZlibCompressor(7, 16, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
		$packets = ["\x01hello", str_repeat("bedrock-packet!", 20), "\x90" . random_bytes(32)];
		$writer = new ByteBufferWriter();
		PacketBatch::encodeRaw($writer, $packets);
		$compressed = "\x00" . $compressor->compress($writer->getData());
		$encrypted = $phpSender->encrypt($compressed);

		$decoded = packetbatch_decode($encrypted, $decryptor, true, $compressor->getNetworkType()->value, $compressor->getMaxDecompressionSize(), 500);
		self::assertSame($packets, $decoded);

		// Also verify EncryptionContext::decrypt() stays in sync with the incremented counter.
		$secondPlain = "\xff\x04test";
		self::assertSame($secondPlain, $nativeReceiver->decrypt($phpSender->encrypt($secondPlain)));
	}
}
