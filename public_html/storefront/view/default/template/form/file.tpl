<?php if(!$no_wrapper){?>
<div class="input-group h-100">
<?php }
if($icon){?>
    <div class="input-group-text" title="<?php echo_html2view($display_name);?>"><?php echo $icon; ?></div>
<?php }?>
    <div class="form-check-inline d-flex flex-wrap form-control me-0">
        <input type="file" name="<?php echo $name ?>" id="<?php echo $id ?>" placeholder="<?php echo $placeholder ?>" <?php echo $attr; ?> class="form-control <?php echo $style?>" <?php if ( $required ) { echo 'required'; }?>/>
        <?php if (is_array($value) && !empty($value['path'])) {
            $fileUrl = HTTPS_SERVER . ltrim(str_replace(DIR_ROOT, '', $value['path']), '/');
            $fileName = basename($value['path']);
        ?>
        <div class="w-100 mt-1">
            <small class="text-muted"><a href="<?php echo_html2view($fileUrl); ?>" target="_blank"><?php echo_html2view($fileName); ?></a></small>
        </div>
        <?php } ?>
        <div id="<?php echo $id ?>_size_error" class="invalid-feedback w-100"></div>
    </div>
<?php if ( $required ) { ?>
    <span class="input-group-text text-danger">*</span>
<?php }
if(!$no_wrapper){?>
    </div>
<?php } ?>
<?php if ((float)$max_file_size > 0) { ?>
<script type="text/javascript">
(function () {
    var input = document.getElementById(<?php js_echo($id); ?>),
        errBox = document.getElementById(<?php js_echo($id . '_size_error'); ?>),
        maxFileSize = <?php echo (float)$max_file_size; ?>, //in KB (1000 bytes)
        msgSizeTooLarge = <?php js_echo($text_max_file_size_error); ?>;
    if (!input) {
        return;
    }
    input.addEventListener('change', function () {
        var errors = [];
        Array.prototype.forEach.call(input.files || [], function (file) {
            var size = file.size / 1000;
            if (size > maxFileSize) {
                errors.push(
                    msgSizeTooLarge
                        .replace(/\{name\}/g, function () { return file.name; })
                        .replace(/\{size\}/g, size.toFixed(2))
                        .replace(/\{maxSize\}/g, maxFileSize)
                );
            }
        });
        if (errors.length) {
            input.value = '';
        }
        input.classList.toggle('is-invalid', errors.length > 0);
        if (errBox) {
            //textContent prevents html injection via file name
            errBox.textContent = errors.join(' ');
            errBox.classList.toggle('d-block', errors.length > 0);
        }
    });
})();
</script>
<?php } ?>
