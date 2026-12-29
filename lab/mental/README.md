# Mental · Weather relay

Two towers receive the same sensor reading. Its counter advances from
0 to 7, then wraps back to 0. Should a tower replace its last reading?

On macOS install SBCL, SDL2 and Cairo with `brew install sbcl sdl2 cairo`.
Run `./play` here. For a terminal session only SBCL is required.

| Command | Use |
| --- | --- |
| `./play --check` | Check the four timelines and both searches |
| `./play --explore` | Compare the rules over all histories within two bounds |
| `./play --repl` | Change the rules interactively |
| `./play --preview frame.png` | Render one frame with the macOS libraries |
| `SDL_VIDEODRIVER=dummy sbcl --script check-sidebar.lisp` | Exercise the graphical controls offscreen |

## First experiment

Start on **Wrap** at tick 4. Tower A accepts a reading only when the
incoming number is greater. Tower B accepts a forward distance of one,
two or three around the dial. Both last saw 7. On receiving 0 they disagree.

Select a tower to inspect it. Use 1–4 to choose a history, arrows to
step, Space to play and Tab to focus the REPL. Drag the divider to resize.
OPEN means the reading is in transit or has yet to depart. PASS accepts
the reading and FAIL discards it. These labels describe the tower's choice.
The clock animates delivery. It supplies no evidence of sample order.

Try these forms one at a time. The REPL executes local Common Lisp with
your account's permissions. Enter only code you trust.

```lisp
(explain 0 7 3)
(explain 0 7 7)
(try-law #'>)
(frame)
(restore)
(explore 7)
```

The trial predicate receives the incoming number first and the previous
number second. Changing it replays the whole history for tower B.

## How much can a receiver infer?

An offset counts samples from the previous reading. Negative means older,
zero means a duplicate and positive means newer. The receiver sees only
the two counter values. The search enumerates all eight previous values
and every integer offset within the selected bound, weighted equally.

With at most three samples of separation, 7 to 0 means one step forward.
With up to seven, the same observation could mean seven steps backward.
Among 120 histories at the wider bound, 56 pairs of counter values each
admit one older and one newer reading. A deterministic yes/no rule must
get at least 56 histories wrong. No amount of tweaking the predicate can
recover evidence absent from the message.
