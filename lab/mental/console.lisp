(in-package :mental)

(defparameter *suggestions*
  #("(selected)" "(delta 0 7)" "(explore 3)" "(explain 0 7)"
    "(try-law #'>)" "(restore)" "(frame)" "(explore 7)"))
(defvar *editing* nil)
(defvar *entry* "")
(defvar *caret* 0)
(defvar *commands* nil)
(defvar *recall* -1)
(defvar *draft* "")
(defvar *scroll* 0)
(defvar *evaluation* nil)
(defvar *lines* nil)
(defvar *split* 0.55)
(defvar *dragging* nil)
(defun divider () (max 620 (min (- *width* 430) (round (* *width* *split*)))))
(defun pane-width () (- *width* (divider) 10))
(defun columns () (floor (- (pane-width) 22) 8))
(defun rows () (floor (- *height* 220) 17))
(defvar *wrapped* nil)
(defvar *wrap-width* nil)

(defun log-lines (text ink)
  (with-input-from-string (stream text)
    (loop for line = (read-line stream nil) while line do
      (push (cons ink line) *lines*)))
  (when (> (length *lines*) 500) (setf (cdr (nthcdr 499 *lines*)) nil))
  (setf *scroll* 0 *wrapped* nil))

(defun transcript ()
  ;; Keep logical lines so resizing never loses a line or preserves an old wrap.
  (let ((width (columns)))
    (unless (and *wrapped* (eql width *wrap-width*))
      (setf *wrapped* nil *wrap-width* width)
      (loop for (ink . line) in (reverse *lines*) do
        (loop for start from 0 by width
              for end = (min (length line) (+ start width))
              do (push (cons ink (subseq line start end)) *wrapped*)
              until (= end (length line)))))
    *wrapped*))

(unless *lines*
  (log-lines "MENTAL>  Common Lisp ready.
Pick a form below or type your own.
Try (explore) to compare the rules." #x92f4b7))

(defun evaluate-entry (text)
  ;; Worker returns plain text. SDL and the transcript stay on the UI thread.
  (let* ((*package* (find-package :mental))
         (*print-circle* t) (*print-level* 8) (*print-length* 60)
         (*print-right-margin* (columns))
         (out (make-string-output-stream))
         (*standard-output* out) (*error-output* out)
         (*standard-input* (make-string-input-stream "")))
    (handler-case
        (progn
          (with-input-from-string (in text)
            (let* ((*read-eval* nil) (form (read in)) (end (gensym)))
              (unless (eq end (read in nil end)) (error "Enter one form at a time."))
              (dolist (result (multiple-value-list (eval form)))
                (format out "~&~S~%" result))))
          (cons #xc9f8df (get-output-stream-string out)))
      (error (condition) (cons #xffb593 (format nil "Error: ~A" condition))))))

(defun edit-mode (active)
  (unless (eq active *editing*)
    (setf *editing* active)
    (if active (begin-input) (end-input))
    (incf *revision*)))

(defun entry-text (text)
  (setf *entry* text *caret* (length text))
  (incf *revision*))

(defun insert-text (text)
  (let ((clean (substitute-if #\Space (complement #'graphic-char-p) text)))
    (setf *entry* (concatenate 'string (subseq *entry* 0 *caret*) clean (subseq *entry* *caret*)))
    (incf *caret* (length clean))
    (incf *revision*)))

(defun recall-entry (delta)
  (when (= *recall* -1) (setf *draft* *entry*))
  (setf *recall* (max -1 (min (1- (length *commands*)) (+ *recall* delta))))
  (entry-text (if (minusp *recall*) *draft* (nth *recall* *commands*))))

(defun submit-entry ()
  (let ((text (string-trim " " *entry*)))
    (unless (or *evaluation* (zerop (length text)))
      (push text *commands*)
      (setf *recall* -1)
      (entry-text "")
      (log-lines (concatenate 'string "> " text) #xffdb80)
      (setf *evaluation* (sb-thread:make-thread (lambda () (evaluate-entry text))
                                                :name "Mental evaluation")))))

(defun collect-result ()
  (when (and *evaluation* (not (sb-thread:thread-alive-p *evaluation*)))
    (let ((result (sb-thread:join-thread *evaluation* :default nil)))
      (setf *evaluation* nil)
      (when result (log-lines (cdr result) (car result)))
      (incf *revision*))))

(defun scroll-log (delta)
  (setf *scroll* (max 0 (min (- (length (transcript)) (rows)) (+ *scroll* delta))))
  (incf *revision*))

(defun remove-at (text pos)
  (concatenate 'string (subseq text 0 pos) (subseq text (1+ pos))))

(defun decode-text (ptr length)
  (let ((bytes (make-array length :element-type '(unsigned-byte 8))))
    (dotimes (i length) (setf (aref bytes i) (sb-sys:sap-ref-8 ptr i)))
    (sb-ext:octets-to-string bytes :external-format :utf-8)))

(defun input-key (code modifiers)
  (case code
    (27 (edit-mode nil))
    ((13 #x40000058) (submit-entry))
    (8 (when (plusp *caret*) (setf *entry* (remove-at *entry* (decf *caret*)))))
    (127 (when (< *caret* (length *entry*)) (setf *entry* (remove-at *entry* *caret*))))
    (#x40000050 (setf *caret* (max 0 (1- *caret*))))
    (#x4000004f (setf *caret* (min (length *entry*) (1+ *caret*))))
    (#x40000052 (recall-entry 1))
    (#x40000051 (recall-entry -1))
    (#x4000004a (setf *caret* 0))
    (#x4000004d (setf *caret* (length *entry*)))
    (#x4000004b (scroll-log (rows)))
    (#x4000004e (scroll-log (- (rows))))
    (117 (when (logtest #xc0 modifiers) (entry-text "")))
    (118 (when (logtest #xcc0 modifiers)
           (with-resource (ptr (clipboard-text) free-text)
             (insert-text (decode-text ptr (text-length ptr)))))))
  (incf *revision*))

(defun text-event (event)
  (when *editing*
    (let ((ptr (sb-sys:sap+ event 12)))
      (insert-text (decode-text ptr (text-length ptr))))))
