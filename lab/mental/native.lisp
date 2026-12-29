(in-package :mental)

;; SDL2 owns the window and input. Cairo rasterises a double-resolution frame.
;; Keep all native calls on the launching thread.
(dolist (lib '("libSDL2.dylib" "libcairo.dylib"))
  (sb-alien:load-shared-object
   (or (loop for dir in '("/opt/homebrew/lib/" "/usr/local/lib/")
             thereis (probe-file (concatenate 'string dir lib)))
       (error "Missing ~A. Install sdl2 and cairo through Homebrew." lib))))

(defmacro foreign (name c-name result &rest types)
  (flet ((type-name (key)
           (ecase key
             (:ptr 'sb-sys:system-area-pointer) (:str 'sb-alien:c-string)
             (:int 'sb-alien:int) (:void 'sb-alien:void)
             (:double 'sb-alien:double))))
    ;; Cocoa can raise FE_INVALID while SDL creates or services a window.
    ;; Mask traps only across the C call. Arguments, model and REPL keep
    ;; the caller's normal SBCL floating-point environment.
    (let ((raw (intern (concatenate 'string "%" (symbol-name name))))
          (args (loop repeat (length types) collect (gensym "ARG"))))
      `(progn
         (sb-alien:define-alien-routine (,c-name ,raw) ,(type-name result)
           ,@(mapcar (lambda (arg key) (list arg (type-name key))) args types))
         (defun ,name ,args
           (sb-int:with-float-traps-masked (:invalid :divide-by-zero :overflow)
             (,raw ,@args)))))))

(foreign sdl-init "SDL_Init" :int :int)
(foreign sdl-quit "SDL_Quit" :void)
(foreign sdl-error "SDL_GetError" :str)
(foreign window "SDL_CreateWindow" :ptr :str :int :int :int :int :int)
(foreign destroy-window "SDL_DestroyWindow" :void :ptr)
(foreign renderer "SDL_CreateRenderer" :ptr :ptr :int :int)
(foreign destroy-renderer "SDL_DestroyRenderer" :void :ptr)
(foreign texture "SDL_CreateTexture" :ptr :ptr :int :int :int :int)
(foreign destroy-texture "SDL_DestroyTexture" :void :ptr)
(foreign upload "SDL_UpdateTexture" :int :ptr :ptr :ptr :int)
(foreign blit "SDL_RenderCopy" :int :ptr :ptr :ptr :ptr)
(foreign present "SDL_RenderPresent" :void :ptr)
(foreign poll-event "SDL_PollEvent" :int :ptr)
(foreign surface "cairo_image_surface_create" :ptr :int :int :int)
(foreign surface-data "cairo_image_surface_get_data" :ptr :ptr)
(foreign surface-stride "cairo_image_surface_get_stride" :int :ptr)
(foreign flush-surface "cairo_surface_flush" :void :ptr)
(foreign destroy-surface "cairo_surface_destroy" :void :ptr)
(foreign context "cairo_create" :ptr :ptr)
(foreign destroy-context "cairo_destroy" :void :ptr)
(foreign scale-context "cairo_scale" :void :ptr :double :double)
(foreign rgb "cairo_set_source_rgb" :void :ptr :double :double :double)
(foreign rectangle "cairo_rectangle" :void :ptr :double :double :double :double)
(foreign fill-path "cairo_fill" :void :ptr)
(foreign move-to "cairo_move_to" :void :ptr :double :double)
(foreign face "cairo_select_font_face" :void :ptr :str :int :int)
(foreign font-size "cairo_set_font_size" :void :ptr :double)
(foreign show-text "cairo_show_text" :void :ptr :str)
(foreign png "cairo_surface_write_to_png" :int :ptr :str)

(defmacro with-resource ((var create release) &body body)
  `(let ((,var ,create))
     (when (zerop (sb-sys:sap-int ,var)) (error "~A" (sdl-error)))
     (unwind-protect (progn ,@body) (,release ,var))))

(defun check-sdl (result)
  (when (minusp result) (error "~A" (sdl-error))))

(defvar *ctx*)
(defparameter *width* 1280)
(defparameter *height* 656)

(defun canvas (callback)
  (with-resource (image (surface 0 (* 2 *width*) (* 2 *height*)) destroy-surface)
    (with-resource (*ctx* (context image) destroy-context)
      (scale-context *ctx* 2d0 2d0)
      (funcall callback image))))

(defun color (hex)
  (rgb *ctx* (/ (ldb (byte 8 16) hex) 255d0)
             (/ (ldb (byte 8 8) hex) 255d0) (/ (ldb (byte 8 0) hex) 255d0)))

(defun box (x y w h ink)
  (color ink)
  (rectangle *ctx* (float x 1d0) (float y 1d0) (float w 1d0) (float h 1d0))
  (fill-path *ctx*))

(defun label (x y size ink text &optional (style :mono))
  (color ink)
  (face *ctx* (if (eq style :mono) "Menlo" "Tahoma") 0
        (if (eq style :bold) 1 0))
  (font-size *ctx* (float size 1d0))
  (move-to *ctx* (float x 1d0) (float y 1d0))
  (show-text *ctx* text))

(foreign line-to "cairo_line_to" :void :ptr :double :double)
(foreign antialias "cairo_set_antialias" :void :ptr :int)
(foreign begin-input "SDL_StartTextInput" :void)
(foreign end-input "SDL_StopTextInput" :void)
(foreign clipboard-text "SDL_GetClipboardText" :ptr)
(foreign free-text "SDL_free" :void :ptr)
(foreign text-length "SDL_strlen" :int :ptr)
(foreign save-canvas "cairo_save" :void :ptr)
(foreign restore-canvas "cairo_restore" :void :ptr)
(foreign translate "cairo_translate" :void :ptr :double :double)
(foreign minimum-size "SDL_SetWindowMinimumSize" :void :ptr :int :int)
(foreign maximize "SDL_MaximizeWindow" :void :ptr)
(foreign get-size "SDL_GetWindowSize" :void :ptr :ptr :ptr)

(defun window-size (window)
  (sb-alien:with-alien ((w sb-alien:int) (h sb-alien:int))
    (get-size window (sb-alien:alien-sap (sb-alien:addr w))
              (sb-alien:alien-sap (sb-alien:addr h)))
    (values w h)))
