(in-package :mental)

;; An offset counts sensor samples, independently of transit time.
(defun offsets (incoming previous bound)
  (check-type bound (integer 0 7))
  (loop for offset from (- bound) to bound
        when (= incoming (mod (+ previous offset) 8)) collect offset))

(defun explain (incoming previous &optional (bound 7))
  (let ((possible (offsets incoming previous bound)))
    (format t "~&Previous ~D, incoming ~D. Possible offsets: ~S~%" previous incoming possible)
    (cond ((null possible) :unseen)
          ((and (some #'plusp possible) (some #'minusp possible)) :ambiguous)
          ((plusp (first possible)) :newer)
          ((zerop (first possible)) :duplicate)
          (t :older))))

(defun explore (&optional (bound 3))
  (check-type bound (integer 0 7))
  (let ((observations 0) (ambiguous 0) (histories 0) (errors-a 0) (errors-b 0))
    (dotimes (previous 8)
      (dotimes (incoming 8)
        (let ((possible (offsets incoming previous bound)))
          (when possible (incf observations))
          (when (rest possible) (incf ambiguous))
          (dolist (offset possible)
            (incf histories)
            (unless (eq (plusp offset) (> incoming previous)) (incf errors-a))
            (unless (eq (plusp offset) (not (null (funcall *trial-law* incoming previous))))
              (incf errors-b))))))
    (format t "~&Offsets -~D through +~D, ~D histories~%~D observed pairs, ~D ambiguous~%Errors: A ~D, B ~D~%"
            bound bound histories observations ambiguous errors-a errors-b)
    (list histories observations ambiguous errors-a errors-b)))
