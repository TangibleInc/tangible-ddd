(defpackage :mental
  (:use :cl)
  (:export :replay :delta :forward-p :*histories*))
(in-package :mental)

;; Label, send tick, arrival tick, incoming counter, previous counter.
(defparameter *histories* '((wrap 1 4 0 7)
                            (echo 2 5 7 0)
                            (repeat 1 3 3 3)
                            (half 2 6 6 2)))

(defun delta (incoming previous) (mod (- incoming previous) 8))

(defun forward-p (incoming previous)
  (<= 1 (delta incoming previous) 3))

(defun replay (history policy)
  (destructuring-bind (label sent arrival incoming previous) history
    (declare (ignore label))
    (assert (<= 0 sent arrival 8))
    (let ((accept (funcall (if (eq policy :increasing) #'> policy) incoming previous)))
      (loop for tick from 0 to 8
            collect (cond ((< tick arrival) 'open) (accept 'pass) (t 'fail))))))
