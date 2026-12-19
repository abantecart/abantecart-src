<input name="<?php echo $name; ?>" id="<?php echo $id; ?>" type="file" class="file <?php echo $style; ?>" multiple="false" <?php echo $attr; ?>>
<?php if ( $required == 'Y' || !empty ($help_url) ) { ?>
	<span class="input-group-addon">
	<?php if ( $required == 'Y') { ?> 
		<span class="required">*</span>
	<?php } ?>	

	<?php if ( !empty ($help_url) ) { ?>
	<span class="help_element"><a href="<?php echo $help_url; ?>" target="new"><i class="fa fa-question-circle fa-lg"></i></a></span>
	<?php } ?>	
	</span>
<?php } ?>
<script type="text/javascript">
jQuery(document).ready(function() {
	var maxFileSize = <?php echo (float)$max_file_size; ?>,
		msgSizeTooLarge = <?php js_echo($text_max_file_size_error); ?>;
	$("#<?php echo $id; ?>").fileinput({
	    overwriteInitial: false,
	    browseClass: 'btn btn-info',
	    showUpload: false,
	    showCaption: true,
	    showPreview: false,
	    browseIcon: '<i class="fa fa-folder-open fa-fw"></i> ',
	    browseLabel: <?php js_echo($text_browse); ?>,
	    initialCaption: <?php js_echo($default_text); ?>,
	    maxFileSize: maxFileSize,
	    msgSizeTooLarge: msgSizeTooLarge
	}).on('fileerror', function (e, file) {
		//preview is disabled, so show error message via alert
		if (file && maxFileSize > 0 && file.size / 1000 > maxFileSize) {
			error_alert(
				msgSizeTooLarge
					.replace(/\{name\}/g, function () { return $('<div>').text(file.name).html(); })
					.replace(/\{size\}/g, (file.size / 1000).toFixed(2))
					.replace(/\{maxSize\}/g, maxFileSize)
			);
		}
	});
});
</script>