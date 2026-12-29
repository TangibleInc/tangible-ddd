<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/** Where a stored wait stands. Values are persisted. */
enum WaitState: string {

  /** The run is parked. Asking its phase again is safe any number of times. */
  case Open = 'open';

  /** A wake ended the wait and is running the run on. The row goes when that wake returns. */
  case Settled = 'settled';

  /** The wake that ended the wait did not get through. An operator decides whether the run goes on. */
  case Interrupted = 'interrupted';

  /** The operator decided that it does. The next try of that wake uses this up, so it counts once. */
  case Rearmed = 'rearmed';
}
