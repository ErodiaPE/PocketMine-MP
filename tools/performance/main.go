// Command performance drives local Bedrock bots against a test server.
package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"math"
	"os"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/df-mc/go-nethernet"
	"github.com/go-gl/mathgl/mgl32"
	"github.com/pion/webrtc/v4"
	"github.com/sandertv/gophertunnel/minecraft"
	"github.com/sandertv/gophertunnel/minecraft/protocol"
	"github.com/sandertv/gophertunnel/minecraft/protocol/login"
	"github.com/sandertv/gophertunnel/minecraft/protocol/packet"
)

// Local only by design: the address is deliberately not configurable.
const (
	address = "127.0.0.1:29641"
	eyes    = 1.62
)

type stats struct {
	Bots            int               `json:"bots"`
	Ready           int               `json:"ready"`
	Seconds         int               `json:"seconds"`
	PacketsIn       uint64            `json:"packets_in"`
	AuthInputsSent  uint64            `json:"auth_inputs_sent"`
	AttacksSent     uint64            `json:"attacks_sent"`
	BreaksSent      uint64            `json:"breaks_sent"`
	HurtConfirms    uint64            `json:"hurt_confirmations"`
	BreakSignals    uint64            `json:"break_signals"`
	Corrections     uint64            `json:"movement_corrections"`
	Disconnected    uint64            `json:"disconnected"`
	InboundByPacket map[string]uint64 `json:"inbound_by_packet"`
	Errors          []string          `json:"errors,omitempty"`
}

var (
	movementOnly = flag.Bool("movement-only", false, "omit attacks and mining")
	ground       = flag.Int("feet-y", 999, "feet height of the flat fixture (default: server spawn)")
	mu           sync.Mutex
	result       = stats{InboundByPacket: map[string]uint64{}}
	stopping     atomic.Bool
)

func count(f func()) { mu.Lock(); f(); mu.Unlock() }

func fail(name string, err error) {
	count(func() { result.Errors = append(result.Errors, name+": "+err.Error()) })
}

type bot struct {
	name string
	conn *minecraft.Conn

	mu      sync.Mutex
	feet    mgl32.Vec3
	players map[uint64]mgl32.Vec3      // other players' feet positions by runtime ID
	pending map[protocol.BlockPos]bool // predicted breaks awaiting confirmation
	target  protocol.BlockPos          // block of the break in progress
	started bool
	dead    bool
}

func (b *bot) read() {
	for {
		pk, err := b.conn.ReadPacket()
		if err != nil {
			if !stopping.Load() {
				count(func() { result.Disconnected++ })
				fail(b.name, err)
			}
			b.mu.Lock()
			b.dead = true
			b.mu.Unlock()
			return
		}
		hurt, broke, corrected := false, false, false
		self := b.conn.GameData().EntityRuntimeID

		b.mu.Lock()
		switch p := pk.(type) {
		case *packet.AddPlayer:
			b.players[p.EntityRuntimeID] = p.Position
		case *packet.MovePlayer:
			if p.EntityRuntimeID == self {
				b.feet = p.Position.Sub(mgl32.Vec3{0, eyes})
			} else if _, ok := b.players[p.EntityRuntimeID]; ok {
				b.players[p.EntityRuntimeID] = p.Position.Sub(mgl32.Vec3{0, eyes})
			}
		case *packet.MoveActorAbsolute:
			if _, ok := b.players[p.EntityRuntimeID]; ok {
				b.players[p.EntityRuntimeID] = p.Position.Sub(mgl32.Vec3{0, eyes})
			}
		case *packet.CorrectPlayerMovePrediction:
			b.feet, corrected = p.Position.Sub(mgl32.Vec3{0, eyes}), true
		case *packet.ActorEvent:
			// Counted only for the receiving bot, so one hit is not counted once per viewer.
			hurt = p.EntityRuntimeID == self && p.EventType == packet.ActorEventHurt
		case *packet.RemoveActor:
			delete(b.players, uint64(p.EntityUniqueID))
		case *packet.LevelEvent:
			// Other bots may have broken the same block. These observations are not unique breaks.
			if p.EventType == packet.LevelEventParticlesDestroyBlock {
				pos := protocol.BlockPos{floor(p.Position[0]), floor(p.Position[1]), floor(p.Position[2])}
				if b.pending[pos] {
					delete(b.pending, pos)
					broke = true
				}
			}
		case *packet.Respawn:
			// The attacks can kill a bot: respawn it so the load stays constant.
			if p.State == packet.RespawnStateSearchingForSpawn {
				_ = b.conn.WritePacket(&packet.Respawn{State: packet.RespawnStateClientReadyToSpawn, EntityRuntimeID: self})
				_ = b.action(self, protocol.PlayerActionRespawn, protocol.BlockPos{})
			} else if p.State == packet.RespawnStateReadyToSpawn {
				b.feet = p.Position.Sub(mgl32.Vec3{0, eyes})
			}
		}
		b.mu.Unlock()

		count(func() {
			result.PacketsIn++
			result.InboundByPacket[strings.TrimPrefix(fmt.Sprintf("%T", pk), "*packet.")]++
			if hurt {
				result.HurtConfirms++
			}
			if broke {
				result.BreakSignals++
			}
			if corrected {
				result.Corrections++
			}
		})
	}
}

// step sends the input of one 20 Hz tick, plus the attack or block break scheduled on it.
func (b *bot) step(index, tick int) error {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.dead {
		return nil
	}
	data := b.conn.GameData()

	// 0.05 block per tick, 4 ticks each way.
	delta := mgl32.Vec3{0.05, 0, 0}
	move := mgl32.Vec2{-1, 0} // yaw 0 faces +Z, so +X is to the player's left.
	if (tick/4)%2 == 1 {
		delta, move = delta.Mul(-1), move.Mul(-1)
	}
	b.feet = b.feet.Add(delta)
	head := b.feet.Add(mgl32.Vec3{0, eyes})

	input := &packet.PlayerAuthInput{
		Position:           head,
		Delta:              delta,
		MoveVector:         move,
		RawMoveVector:      move,
		AnalogueMoveVector: move,
		InputData:          protocol.NewInputFlags(packet.InputFlagCount),
		InputMode:          packet.InputModeMouse,
		PlayMode:           packet.PlayModeNormal,
		InteractionModel:   packet.InteractionModelCrosshair,
		Tick:               uint64(tick),
		CameraOrientation:  mgl32.Vec3{0, 0, 1},
	}
	if *movementOnly {
		if err := b.conn.WritePacket(input); err != nil {
			return err
		}
		count(func() { result.AuthInputsSent++ })
		return nil
	}
	var action int32
	breaking := false
	switch (tick + index) % 20 {
	case 5: // start breaking
		// A new floor block of the 5x5 around the feet each time, as a broken one stays air.
		// 24 blocks per spawn area, shared by bots standing together; restore the floor for longer runs.
		cell := (tick/20 + index) % 24
		if cell >= 12 {
			cell++ // skip the block under the feet
		}
		b.target = protocol.BlockPos{
			floor(b.feet[0]) + int32(cell%5-2),
			floor(b.feet[1] - 0.5),
			floor(b.feet[2]) + int32(cell/5-2),
		}
		action, breaking = protocol.PlayerActionStartBreak, true
		b.started = true
	case 19:
		if b.started {
			action, breaking = protocol.PlayerActionPredictDestroyBlock, true
			b.pending[b.target] = true
			b.started = false
		}
	}
	if breaking {
		input.InputData.Set(packet.InputFlagPerformBlockActions)
		input.BlockActions = protocol.Option([]protocol.PlayerBlockAction{{Action: action, BlockPos: b.target, Face: 1}})
	}
	if err := b.conn.WritePacket(input); err != nil {
		return err
	}
	count(func() {
		result.AuthInputsSent++
		if breaking && action == protocol.PlayerActionPredictDestroyBlock {
			result.BreaksSent++
		}
	})

	var held protocol.ItemInstance // bots fight and dig bare-handed
	// Bots are staggered over the second so that not everything lands on the same tick.
	switch (tick + index) % 20 {
	case 0: // attack the closest player in reach
		var target uint64
		best := float32(3)
		for id, pos := range b.players {
			if d := pos.Sub(b.feet).Len(); d < best || (d == best && (target == 0 || id < target)) {
				target, best = id, d
			}
		}
		if target == 0 {
			break
		}
		if err := b.conn.WritePacket(&packet.Animate{ActionType: packet.AnimateActionSwingArm, EntityRuntimeID: data.EntityRuntimeID}); err != nil {
			return err
		}
		if err := b.conn.WritePacket(&packet.InventoryTransaction{TransactionData: &protocol.UseItemOnEntityTransactionData{
			TargetEntityRuntimeID: target,
			ActionType:            protocol.UseItemOnEntityActionAttack,
			HeldItem:              held,
			Position:              head,
		}}); err != nil {
			return err
		}
		count(func() { result.AttacksSent++ })
	}
	return nil
}

func (b *bot) action(id uint64, action int32, pos protocol.BlockPos) error {
	return b.conn.WritePacket(&packet.PlayerAction{EntityRuntimeID: id, ActionType: action, BlockPosition: pos, ResultPosition: pos, BlockFace: 1})
}

func connect(ctx context.Context, i int) (*bot, error) {
	name := fmt.Sprintf("Bench%02d", i)
	// Synthetic, distinct offline identities for local servers that key players by numeric ID.
	var settings webrtc.SettingEngine
	settings.SetIncludeLoopbackCandidate(true)
	network := minecraft.NetherNet{Dialer: nethernet.Dialer{API: webrtc.NewAPI(webrtc.WithSettingEngine(settings))}}
	dialer := minecraft.Dialer{
		KeepXBLIdentityData: true,
		ClientData:          login.ClientData{ArmSize: "wide", SkinColour: "#ffffff"},
		IdentityData:        login.IdentityData{DisplayName: name, XUID: fmt.Sprint(100000 + i), PlayFabID: fmt.Sprintf("%016X", 100000+i)},
	}
	conn, err := dialer.DialContextNetwork(ctx, network, "http://"+address)
	if err != nil {
		return nil, fmt.Errorf("%s: dial: %w", name, err)
	}
	if err := conn.DoSpawnTimeout(20 * time.Second); err != nil {
		_ = conn.Close()
		return nil, fmt.Errorf("%s: spawn: %w", name, err)
	}
	feet := conn.GameData().PlayerPosition.Sub(mgl32.Vec3{0, eyes})
	if *ground != 999 {
		feet[1] = float32(*ground)
	}
	return &bot{
		name:    name,
		conn:    conn,
		feet:    feet,
		players: map[uint64]mgl32.Vec3{},
		pending: map[protocol.BlockPos]bool{},
	}, nil
}

func floor(v float32) int32 { return int32(math.Floor(float64(v))) }

func main() {
	spacing := flag.Duration("spacing", 150*time.Millisecond, "delay between logins (0 to 2s)")
	n := flag.Int("n", 16, "number of bots (1-100)")
	seconds := flag.Int("seconds", 20, "scenario duration (1-600)")
	flag.Parse()
	if *spacing < 0 || *spacing > 2*time.Second || *n < 1 || *n > 100 || *seconds < 1 || *seconds > 600 {
		fmt.Fprintln(os.Stderr, "-n must be 1-100 and -seconds 1-600")
		os.Exit(2)
	}
	result.Bots, result.Seconds = *n, *seconds

	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Second+time.Duration(*n)*(*spacing))
	defer cancel()

	bots := make([]*bot, *n)
	var wg, readers sync.WaitGroup
	for i := range bots {
		if i > 0 {
			time.Sleep(*spacing)
		}
		wg.Add(1)
		go func() {
			defer wg.Done()
			b, err := connect(ctx, i)
			if err != nil {
				count(func() { result.Errors = append(result.Errors, err.Error()) })
				return
			}
			bots[i] = b
			count(func() { result.Ready++ })
			readers.Add(1)
			go func() { defer readers.Done(); b.read() }()
		}()
	}
	wg.Wait()

	if result.Ready == *n {
		time.Sleep(2 * time.Second)
		fmt.Println("READY")
		// A stalled server must not hang the run: closing the connections unblocks writes.
		watchdog := time.AfterFunc(time.Duration(*seconds+15)*time.Second, func() {
			fmt.Fprintln(os.Stderr, "scenario timed out")
			os.Exit(1)
		})
		ticker := time.NewTicker(time.Second / 20)
		for tick := 1; tick <= *seconds*20; tick++ {
			<-ticker.C
			for i, b := range bots {
				if err := b.step(i, tick); err != nil {
					fail(b.name, err)
					b.mu.Lock()
					b.dead = true
					b.mu.Unlock()
				}
			}
		}
		ticker.Stop()
		time.Sleep(time.Second) // late confirmations
		fmt.Println("DONE")
		watchdog.Stop()
	}

	stopping.Store(true)
	for _, b := range bots {
		if b != nil {
			_ = b.conn.Close()
		}
	}
	done := make(chan struct{})
	go func() { readers.Wait(); close(done) }()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
	}

	mu.Lock()
	defer mu.Unlock()
	if err := json.NewEncoder(os.Stdout).Encode(result); err != nil {
		fmt.Fprintln(os.Stderr, err)
	}
	if result.Ready != *n || len(result.Errors) > 0 {
		mu.Unlock()
		os.Exit(1)
	}
}
