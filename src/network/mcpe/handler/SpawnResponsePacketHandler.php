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

namespace pocketmine\network\mcpe\handler;

use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\EmoteListPacket;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ServerboundLoadingScreenPacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;

#[SilentDiscard(EmoteListPacket::class, comment: "Probably not needed?")]
#[SilentDiscard(InteractPacket::class, comment: "Player interacting with itself somehow")]
#[SilentDiscard(MobEquipmentPacket::class, comment: "Player equipping its held item on spawn, not needed")]
#[SilentDiscard(PlayerAuthInputPacket::class, comment: "Spammed after StartGame even though player has no controls")]
#[SilentDiscard(ServerboundLoadingScreenPacket::class, comment: "Not used, arrives with SetLocalPlayerAsInitialized")]
final class SpawnResponsePacketHandler extends PacketHandler{
	use ClientCacheBlobStatusHandlerTrait;

	private ?NetworkSession $session;
	/** @phpstan-var \Closure() : void */
	private \Closure $responseCallback;

	/**
	 * Accept both Axolotl's callback-only form and Erodia's (session, callback), including named arguments.
	 * Pass the session to handle chunk cache reports and dimension acknowledgements during spawn.
	 * @phpstan-param NetworkSession|(\Closure() : void)|null $session
	 * @phpstan-param (\Closure() : void)|null $responseCallback
	 */
	public function __construct(NetworkSession|\Closure|null $session = null, ?\Closure $responseCallback = null){
		if($session instanceof \Closure){
			if($responseCallback !== null){
				throw new \TypeError("Only one response callback can be provided");
			}
			$responseCallback = $session;
			$session = null;
		}
		$this->session = $session;
		$this->responseCallback = $responseCallback ?? throw new \TypeError("A response callback is required");
	}

	public function handlePlayerAction(PlayerActionPacket $packet) : bool{
		return $this->session?->handleDimensionChangeAck($packet) ?? false;
	}

	public function handleSetLocalPlayerAsInitialized(SetLocalPlayerAsInitializedPacket $packet) : bool{
		($this->responseCallback)();
		return true;
	}
}
