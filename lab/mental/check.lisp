(in-package :mental)

(loop for history in *histories*
      for (a b) in '((fail pass) (pass fail) (fail fail) (pass fail))
      for arrival = (third history) do
        (loop for policy in (list :increasing #'forward-p)
              for expected in (list a b) do
                (loop for state in (replay history policy)
                      for tick from 0 do
                        (assert (eq state (if (< tick arrival) 'open expected))))))
(assert (= 4 (fourth (frame))))
(try-law #'>)
(assert (null (fourth (frame))))
(restore)
(assert (= 4 (fourth (frame))))
(assert (equal (explore 3) '(56 56 0 12 0)))
(assert (equal (explore 7) '(120 64 56 56 56)))
(assert (eq :ambiguous (explain 0 7)))
(assert (eq :newer (explain 0 7 3)))
(assert (eq :unseen (explain 6 2 3)))
(assert (eq :duplicate (explain 3 3)))
(format t "72 tower states, live rule changes and both search bounds passed.~%")
