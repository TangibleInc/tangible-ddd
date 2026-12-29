(in-package :mental)

;; Both receivers see the same pair of counter values.
(defvar *trial-law* #'forward-p)
(defvar *index* 0)
(defvar *tick* 4)
(defvar *running* t)
(defvar *playing* nil)
(defvar *revision* 0)

(defun selected () (copy-list (nth *index* *histories*)))

(defun try-law (predicate)
  "Try a predicate of (incoming previous) on tower B."
  (let ((fn (coerce predicate 'function)))
    (dolist (history *histories*)
      (replay history fn))
    (setf *trial-law* fn)
    :installed))

(defun restore () (try-law #'forward-p))

(defun frame ()
  ;; Snapshot one trial law for both the labels and the timeline.
  (let* ((history (selected))
         (law *trial-law*)
         (a (replay history :increasing))
         (b (replay history law)))
    (list history a b (mismatch a b))))

(defun seek-tick (n)
  (setf *playing* nil *tick* (max 0 (min 8 n))))

(defun toggle-play ()
  (when (= *tick* 8) (setf *tick* 0))
  (setf *playing* (not *playing*)))

(defun repl ()
  (let ((*package* (find-package :mental)))
    (format t "~&Try (explore), (selected), (frame), (try-law (constantly t)), (restore) or (stop).~%")
    (loop while *running* do
      (format t "~&MENTAL> ")
      (finish-output)
      (handler-case
          (let ((form (read *standard-input* nil :eof)))
            (when (eq form :eof) (return))
            (dolist (value (multiple-value-list (eval form)))
              (print value)))
        (error (condition) (format t "~&~A~%" condition)))
      (incf *revision*))))

(defun stop () (setf *running* nil))
