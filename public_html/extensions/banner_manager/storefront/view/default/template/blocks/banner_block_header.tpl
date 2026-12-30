<div id="banner_<?php echo $block_details['block_txt_id'] . '_' . $block_details['instance_id'] ?>" class="container-fluid">
<?php if ( $block_framed ) { ?>
		<div class="block_frame block_frame_<?php echo $block_details['block_txt_id']; ?>"
					 id="block_frame_<?php echo $block_details['block_txt_id'] . '_' . $block_details['instance_id'] ?>">
      	<h1 class="heading1"><span class="maintext"><?php echo $heading_title; ?></span><span class="subtext"><?php echo $heading_subtitle; ?></span></h1>
<?php }
if(is_array($content) && $content){
		foreach($content as $banner){
			echo '<div class="pull-left" data-banner-id="'.$banner['banner_id'].'">';
			if($banner['banner_type']==1 && is_array($banner['images'])){
				foreach($banner['images'] as $img){
					echo '<a href="'.$banner['target_url'].'" '.($banner['blank'] ? ' target="_blank" ': '').'>';
					if($img['origin']=='internal'){
						echo '<img src="'.$img['main_url'].'" title="'.html2view($img['title']).'" alt="'.html2view($img['title']).'">';
					}else{
						echo $img['main_html'];
					}
					echo '</a>';
				}
			}else{
				echo $banner['description'];
			}
		echo '</div>';
		}
}
if ( $block_framed ) { ?>
		</div>
<?php } ?>
</div>
