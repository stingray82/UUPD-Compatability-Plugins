<?php
/** Shared, provider-scoped deploy.sh release receiver. Distributed with each adapter. */
defined('ABSPATH') || exit;
if (!class_exists('UUPD_Native_Release_Receiver')) {
final class UUPD_Native_Release_Receiver {
    private static $providers = [];
    public static function boot($provider) {
        self::$providers[$provider] = true;
        if (count(self::$providers) !== 1) return;
        add_action('rest_api_init', [__CLASS__, 'routes'], 99);
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('add_meta_boxes', [__CLASS__, 'boxes']);
        add_action('save_post', [__CLASS__, 'saveProduct']);
    }
    private static function type($p) { return ['wsl'=>'product','edd'=>'download','fluent'=>'fluent-products','hoster'=>'downloads'][$p]; }
    private static function key($p, $suffix) { return '_uupd_'.$p.'_release_'.$suffix; }
    public static function normalize($value, $inherit=false) {
        if (!is_string($value) && !is_int($value)) return null;
        $value=strtolower(trim((string)$value));
        if ($value==='') return $inherit ? '' : 'all';
        if ($value==='all') return $value;
        if (!preg_match('/^[0-9]+$/D',$value)) return null;
        $value=ltrim($value,'0') ?: '0'; $max=(string)PHP_INT_MAX;
        return strlen($value)>strlen($max) || (strlen($value)===strlen($max) && strcmp($value,$max)>0) ? null : $value;
    }
    public static function limit($p,$id=0) {
        $local=$id ? self::normalize(get_post_meta($id,self::key($p,'limit'),true),true) : '';
        return $local!==null && $local!=='' ? $local : (self::normalize(get_option('uupd_'.$p.'_release_limit','all')) ?? 'all');
    }
    public static function menu() {
        foreach (self::$providers as $p=>$unused) add_options_page('UUPD '.ucfirst($p).' releases','UUPD '.ucfirst($p).' releases','manage_options','uupd-'.$p.'-releases',static function() use($p){self::settings($p);});
    }
    public static function settings($p) {
        if (!current_user_can('manage_options')) return;
        $id=isset($_REQUEST['product_id']) ? absint($_REQUEST['product_id']) : 0;
        $valid=$id && get_post_type($id)===self::type($p) && current_user_can('edit_post',$id);
        $error='';
        if (isset($_POST['uupd_release_save'])) {
            check_admin_referer('uupd_release_'.$p);
            $global=self::normalize(wp_unslash($_POST['global_limit'] ?? ''));
            $local=self::normalize(wp_unslash($_POST['product_limit'] ?? ''),true);
            if ($global===null || $local===null) $error='Enter all or a non-negative whole number. Previous values preserved.';
            elseif ($id && !$valid) $error='Choose a valid product for this provider.';
            else {update_option('uupd_'.$p.'_release_limit',$global); if($valid) update_post_meta($id,self::key($p,'limit'),$local);}
        }
        echo '<div class="wrap"><h1>UUPD '.esc_html(ucfirst($p)).' release retention</h1>';
        if ($error) echo '<div class="notice notice-error"><p>'.esc_html($error).'</p></div>';
        echo '<form method="get"><input type="hidden" name="page" value="uupd-'.esc_attr($p).'-releases"><label>Product ID <input type="number" min="1" name="product_id" value="'.esc_attr($id ?: '').'"></label>'; submit_button('Choose product','secondary','choose',false); echo '</form>';
        echo '<form method="post">'; wp_nonce_field('uupd_release_'.$p);
        echo '<p><label>Global previous releases to retain <input name="global_limit" value="'.esc_attr(self::limit($p)).'"></label></p>';
        if ($valid) echo '<input type="hidden" name="product_id" value="'.esc_attr($id).'"><p><label>'.esc_html(get_the_title($id)).' override <input name="product_limit" value="'.esc_attr(get_post_meta($id,self::key($p,'limit'),true)).'" placeholder="'.esc_attr(self::limit($p)).'"></label></p>';
        echo '<p>Default: all. A number counts previous versions alongside the new release; 0 keeps only the new release. A blank product override inherits the current global setting; all explicitly keeps every release. Applies after append-mode API ZIP publishes. Manual files and physical ZIPs are preserved.</p>';
        submit_button('Save release limits','primary','uupd_release_save'); echo '</form></div>';
    }
    public static function boxes() { foreach(self::$providers as $p=>$unused) add_meta_box('uupd-'.$p.'-retention','API release retention',static function($post) use($p){wp_nonce_field('uupd_retention_'.$p,'uupd_retention_nonce_'.$p); echo '<p>Previous releases to retain</p><input name="uupd_retention_'.$p.'" value="'.esc_attr(get_post_meta($post->ID,self::key($p,'limit'),true)).'" placeholder="'.esc_attr(self::limit($p)).'"><p>Blank inherits global; all keeps every release; 0 keeps only the new release.</p>';},self::type($p),'side'); }
    public static function saveProduct($id) {
        if(wp_is_post_revision($id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('edit_post',$id))return;
        foreach(self::$providers as $p=>$unused) {
            if(get_post_type($id)!==self::type($p) || !isset($_POST['uupd_retention_'.$p],$_POST['uupd_retention_nonce_'.$p]) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['uupd_retention_nonce_'.$p])),'uupd_retention_'.$p))continue;
            $value=self::normalize(wp_unslash($_POST['uupd_retention_'.$p]),true);
            if($value!==null)update_post_meta($id,self::key($p,'limit'),$value);
            else set_transient('uupd_release_error_'.get_current_user_id(),'Invalid release retention limit. Previous value preserved.',60);
        }
    }
    public static function routes() {
        register_rest_route('uupd/v1','/products/(?P<slug>[a-z0-9_.-]+)/release',['methods'=>'POST','callback'=>[__CLASS__,'release'],'permission_callback'=>[__CLASS__,'permission']]);
        foreach(self::$providers as $p=>$unused) register_rest_route('uupd/v1','/'.$p.'/products/(?P<slug>[a-z0-9_.-]+)/release',['methods'=>'POST','callback'=>static function($r)use($p){return self::release($r,$p);},'permission_callback'=>static function($r)use($p){return self::permission($r,$p);}]);
        if(isset(self::$providers['hoster'])) register_rest_route('hoster/v1','/downloads/(?P<slug>[^/]+)/release',['methods'=>'POST','callback'=>static function($r){return self::release($r,'hoster');},'permission_callback'=>static function($r){return self::permission($r,'hoster');}],true);
    }
    private static function find($p,$r) {
        $slug=(string)$r['slug']; $type=self::type($p);
        $keys=['_uupd_plugin_slug'];
        if($p==='edd')$keys[]='_edd_sl_item_shortname';
        if($p==='wsl')$keys=array_merge($keys,['_sl_software_title','_sl_software_unique_title']);
        $mq=['relation'=>'OR']; foreach($keys as $key)$mq[]=['key'=>$key,'value'=>$slug];
        $args=['post_type'=>$type,'post_status'=>['publish','draft','private','pending','future'],'posts_per_page'=>2,'fields'=>'ids'];
        $ids=get_posts($args+['meta_query'=>$mq]);
        if(!$ids)$ids=get_posts($args+['name'=>$slug]);
        $ids=array_values(array_unique(array_map('intval',$ids)));
        if(count($ids)>1)return new WP_Error('release_ambiguous','Multiple products share this slug.',['status'=>409]);
        $id=$ids ? $ids[0] : 0;
        if($id) {
            $configured=(string)get_post_meta($id,'_uupd_plugin_slug',true);
            if($configured!=='' && $configured!==$slug)return new WP_Error('release_slug_mismatch','The configured UUPD slug differs from the requested slug.',['status'=>409]);
        }
        $explicit=absint($r->get_param($p==='edd'?'download_id':'product_id'));
        if($explicit && $explicit!==$id)return new WP_Error('release_id_mismatch','Product ID does not match the software slug.',['status'=>409]);
        return $id;
    }
    private static function target($r,$provider=null) {
        $matches=[];
        foreach(self::$providers as $p=>$unused) {
            if($provider && $provider!==$p)continue;
            $id=self::find($p,$r); if(is_wp_error($id))return $id;
            if($id)$matches[]=[$p,$id];
        }
        if(count($matches)!==1)return new WP_Error('release_target',count($matches)?'Slug matches multiple providers; use the provider-specific release route.':'Unknown software product.',['status'=>count($matches)?409:404]);
        return $matches[0];
    }
    public static function permission($r,$provider=null) {
        if(!is_user_logged_in())return new WP_Error('release_auth','Use a WordPress Application Password.',['status'=>401]);
        $target=self::target($r,$provider);if(is_wp_error($target))return $target;
        list($p,$id)=$target;
        if(!current_user_can('edit_post',$id)||!current_user_can('upload_files')||!current_user_can('manage_options'))return new WP_Error('release_forbidden','Insufficient release permissions.',['status'=>403]);
        if($r->get_param('publish') && !current_user_can(get_post_type_object(self::type($p))->cap->publish_posts))return new WP_Error('release_publish','Publishing permission required.',['status'=>403]);
        return true;
    }
    private static function map($p,$id) {$map=get_post_meta($id,self::key($p,'downloads'),true);return is_array($map)?$map:[];}
    private static function put($id,$key,$value) { update_post_meta($id,$key,wp_slash($value)); if(get_post_meta($id,$key,true)!=$value)throw new RuntimeException('Could not save '.$key); }
    private static function rows($p,$id) {
        if($p==='wsl')return wc_get_product($id)->get_downloads();
        if($p==='edd'){$rows=get_post_meta($id,'edd_download_files',true);return is_array($rows)?$rows:[];}
        if($p==='fluent') { $rows=[];foreach(\FluentCart\App\Models\ProductDownload::query()->where('post_id',$id)->get() as $row)$rows[(string)$row->id]=$row; return $rows; }
        return self::map($p,$id);
    }
    private static function file($p,$row) {return $p==='wsl'?(string)$row->get_file():($p==='edd'?(string)$row['file']:($p==='fluent'?(string)$row->file_path:(string)$row['file']));}
    private static function fcSettings($id) {$row=\FluentCart\App\Models\ProductMeta::query()->where('object_id',$id)->where('meta_key','license_settings')->first();return $row && is_array($row->meta_value)?$row->meta_value:[];}
    private static function validateProvider($p,$id) {
        if($p==='wsl' && (!function_exists('wc_get_product') || get_post_meta($id,'_sl_enabled',true)!=='yes'))throw new RuntimeException('Enable WooCommerce Software License for this product.');
        if($p==='edd' && (!function_exists('edd_get_download_files') || !in_array(get_post_meta($id,'_edd_sl_enabled',true),['1','yes',1,true],true)))throw new RuntimeException('Enable EDD Software Licensing for this Download.');
        if($p==='fluent') {
            if(!class_exists('FluentCartPro\App\Modules\Licensing\Services\LicenseHelper') || !class_exists('FluentCart\App\Services\FileSystem\FileManager'))throw new RuntimeException('FluentCart Pro licensing and native Local storage are required.');
            $settings=self::fcSettings($id);
            if(($settings['enabled']??'no')!=='yes')throw new RuntimeException('Enable FluentCart licensing before deploying.');
            if(!empty($settings['manifest']) || !empty($settings['signature']))throw new RuntimeException('This product uses signed releases. Publish through its native signed-release workflow.');
        }
        if($p==='hoster' && (!function_exists('hoster_private_new_dir') || get_post_meta($id,'is_github',true)==='1'))throw new RuntimeException('Hoster private storage is required; disable GitHub sync before API publishing.');
    }
    private static function upload($p,$id,$version,$slug,$upload) {
        if(!is_array($upload)||($upload['error']??-1)!==UPLOAD_ERR_OK||!is_uploaded_file($upload['tmp_name']??'') || strtolower(pathinfo($upload['name']??'',PATHINFO_EXTENSION))!=='zip')throw new RuntimeException('A valid uploaded ZIP is required.');
        if(!class_exists('ZipArchive'))throw new RuntimeException('PHP ZipArchive is required.');
        $zip=new ZipArchive();if($zip->open($upload['tmp_name'],ZipArchive::CHECKCONS)!==true)throw new RuntimeException('Corrupt ZIP.');
        $found=false;
        for($i=0;$i<$zip->numFiles;$i++) { $member=$zip->getNameIndex($i);if(strpos($member,'../')!==false||strpos($member,'..\\')!==false||substr($member,0,1)==='/'||preg_match('/^[A-Za-z]:/',$member)){$zip->close();throw new RuntimeException('Unsafe ZIP member.');}if(strpos($member,$slug.'/')===0&&substr($member,-1)!=='/')$found=true; }
        $zip->close();if(!$found)throw new RuntimeException('ZIP must contain the software slug folder at its root.');
        if($p==='fluent')return self::fluentUpload($upload,$slug.'-'.$version.'.zip');
        $base=wp_upload_dir();if(!empty($base['error']))throw new RuntimeException('Uploads unavailable.');
        $sub=$p==='wsl'?'woocommerce_uploads/uupd-wsl-releases':($p==='edd'?'edd/uupd-releases':'');
        $dir=$p==='hoster'?hoster_private_new_dir():trailingslashit($base['basedir']).$sub;
        if(!$dir||!wp_mkdir_p($dir))throw new RuntimeException('Cannot create protected storage.');
        $dir=trailingslashit($dir);
        if(!file_exists($dir.'.htaccess') && file_put_contents($dir.'.htaccess',"Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n")===false)throw new RuntimeException('Cannot protect upload storage.');
        if(!file_exists($dir.'index.html'))file_put_contents($dir.'index.html','');
        $name=wp_unique_filename($dir,$slug.'-'.$version.'-'.wp_generate_password(12,false).'.zip');$path=$dir.$name;
        if(!move_uploaded_file($upload['tmp_name'],$path)||!is_readable($path)||filesize($path)<1)throw new RuntimeException('Cannot store ZIP.');
        @chmod($path,0640);
        return ['path'=>$path,'file'=>$p==='edd'?trailingslashit($base['baseurl']).$sub.'/'.$name:$path,'size'=>filesize($path)];
    }
	private static function fluentUpload($file, $filename) {
		$tmp = (string) $file['tmp_name'];
		$size = (int) filesize($tmp);
		if ($size <= 0) return new WP_Error('fluent_release_upload', 'Uploaded ZIP is empty or unreadable.', ['status' => 400]);
		try {
			$native_file = new \FluentCart\Framework\Http\Request\File($tmp, $filename, 'application/zip', $size, UPLOAD_ERR_OK);
			$manager = new \FluentCart\App\Services\FileSystem\FileManager('local');
			$result = $manager->uploadFile($tmp, $filename, $native_file, []);
			if (is_wp_error($result)) return $result;
			$path = is_array($result) ? (string) ($result['path'] ?? '') : '';
			if ($path === '' || !\FluentCart\App\Services\FileSystem\StoragePath::isSafe($path)
				|| ($result['file']['driver'] ?? '') !== 'local') {
				return new WP_Error('fluent_release_storage', 'FluentCart did not return a valid local upload path.', ['status' => 500]);
			}
			$stored = $manager->getFilePath($path);
			if (!$stored || !is_file($stored) || (int) filesize($stored) !== $size) {
				return new WP_Error('fluent_release_storage', 'FluentCart could not verify the uploaded ZIP.', ['status' => 500]);
			}
			return ['path' => $path, 'file' => $path, 'size' => $size];
		} catch (\Throwable $e) {
			return new WP_Error('fluent_release_storage', 'FluentCart native upload failed. Check local storage settings and PHP logs.', ['status' => 500]);
		}
	}

    private static function publishFile($p,$id,$version,$slug,$stored,$map,$mode) {
        $rows=self::rows($p,$id);$owned=$map[$version]??null;
        $key=$owned ? (string)$owned['id'] : wp_generate_uuid4();
        if($owned && $p!=='edd' && isset($rows[$key]) && self::file($p,$rows[$key])!==$owned['file'])throw new RuntimeException('This version has a manually edited download.');
        if($p==='wsl') {
            $product=wc_get_product($id);$row=new WC_Product_Download();$row->set_id($key);$row->set_name($slug.' '.$version);$row->set_file($stored['file']);
            // Replace retires only bridge-owned rows, preserving manual files.
            // Archived rows remain; append retention is the guarded retirement path.
            unset($rows[$key]);$product->set_downloadable(true);$product->set_downloads([$key=>$row]+$rows);$product->save(); self::grantWslDownloads($id,$key);
        } elseif($p==='edd') {
            // Numeric keys and matching indexes are EDD's editor representation.
            // Resolve ownership by exact file URL, since EDD may reindex rows.
            $next=[];foreach($rows as $row) {
                if($owned && $row['file']===$owned['file']) { if(($row['condition']??'all')!=='all')throw new RuntimeException('This release has a manually changed price condition.'); continue; }
                $remove=false;
                if(!$remove)$next[]=$row;
            }
            array_unshift($next,['name'=>$slug.' '.$version,'file'=>$stored['file'],'condition'=>'all']);
            foreach($next as $index=>&$row)$row['index']=$index;unset($row);
            self::put($id,'edd_download_files',$next);self::put($id,'_edd_sl_upgrade_file_key','0');self::put($id,'_edd_default_file','0');$key='0';
        } elseif($p==='fluent') {
            $row=$owned && isset($rows[$key]) ? $rows[$key] : new \FluentCart\App\Models\ProductDownload();
            if(!$row->id){$row->post_id=$id;$row->download_identifier=wp_generate_uuid4();$settings=self::fcSettings($id);$previous=$rows[(string)($settings['global_update_file']??'')]??null;$row->product_variation_id=$previous && is_array($previous->product_variation_id)?$previous->product_variation_id:[];$row->settings=$previous && is_array($previous->settings)?$previous->settings:['bucket'=>''];$row->serial=(int)\FluentCart\App\Models\ProductDownload::query()->where('post_id',$id)->max('serial')+1;}
            $row->title=$slug.' '.$version;$row->type='zip';$row->driver='local';$row->file_name=$slug.'-'.$version.'.zip';$row->file_path=$stored['file'];$row->file_url=$stored['file'];$row->file_size=$stored['size'];
            if($row->save()===false||!$row->id)throw new RuntimeException('Cannot save FluentCart download.');$key=(string)$row->id;
            $detail=\FluentCart\App\Models\ProductDetail::query()->where('post_id',$id)->first();if(!$detail)throw new RuntimeException('Missing FluentCart product detail.');$detail->manage_downloadable=1;if($detail->save()===false)throw new RuntimeException('Cannot enable product downloads.');
            $settings=self::fcSettings($id);$settings['global_update_file']=$key;
            \FluentCart\App\Models\ProductMeta::updateOrCreate(['object_id'=>$id,'meta_key'=>'license_settings'],['meta_value'=>$settings]);
            if((string)(self::fcSettings($id)['global_update_file']??'')!==$key)throw new RuntimeException('Cannot select FluentCart update file.');
        } else {
            // Write the native pointer without calling the destructive native replacement helper.
            $base=realpath(wp_get_upload_dir()['basedir']);$real=realpath($stored['path']);$private=realpath(hoster_private_base_dir());
            if(!$real||!$private||strpos($real,$private.DIRECTORY_SEPARATOR)!==0)throw new RuntimeException('Invalid Hoster private path.');
            self::put($id,'_hoster_private_file',ltrim(substr($real,strlen($base)),'/\\'));self::put($id,'_hoster_private_source','upload:'.md5_file($real));self::put($id,'download_url','');
        }
        return ['id'=>$key,'file'=>$stored['file']];
    }
    /** Carry forward existing order entitlements, including remaining limits and expiry.
     * WSL requires a Woo permission for every downloadable row before it returns any link.
     */
    private static function grantWslDownloads($id,$key) {
        $store=WC_Data_Store::load('customer-download');$page=1;
        do {
            $permissions=$store->get_downloads(['product_id'=>$id,'limit'=>100,'page'=>$page++]);
            foreach($permissions as $permission) {
                if($permission->get_download_id()===$key)continue;
                $existing=$store->get_downloads(['product_id'=>$id,'order_id'=>$permission->get_order_id(),'download_id'=>$key,'return'=>'ids','limit'=>1]);
                if($existing)continue;
                $data=$permission->get_data();unset($data['id']);$data['download_id']=$key;
                $new=new WC_Customer_Download();$new->set_props($data);if(!$new->save())throw new RuntimeException('Cannot preserve WSL order download permissions. Retry this ZIP publish.');
            }
        }while(count($permissions)===100);
    }
    private static function fields($p,$id,$version,$r) {
        $maps=[
            'wsl'=>['version'=>'_sl_new_version','requires_wp'=>'_sl_version_required','tested_wp'=>'_sl_tested_up_to','requires_php'=>'_uupd_requires_php','changelog'=>'_sl_changelog','upgrade_notice'=>'_sl_update_nottice'],
            'edd'=>['version'=>'_edd_sl_version','requires_wp'=>'_uupd_requires_at_least','tested_wp'=>'_uupd_tested_up_to','requires_php'=>'_uupd_requires_php','changelog'=>'_edd_sl_changelog','upgrade_notice'=>'_edd_sl_upgrade_notice'],
            'fluent'=>['version'=>'_uupd_current_version','requires_wp'=>'_uupd_requires_at_least','tested_wp'=>'_uupd_tested_up_to','requires_php'=>'_uupd_requires_php','changelog'=>'_uupd_changelog'],
            'hoster'=>['version'=>'version','requires_wp'=>'requires','tested_wp'=>'tested','requires_php'=>'requires_php','changelog'=>'changelog']
        ];
        foreach($maps[$p] as $field=>$key)if($field==='version'||$r->has_param($field)) {
            $value=$field==='version'?$version:(string)$r->get_param($field);
            if($field==='changelog') {
                $value=wp_kses_post($value);
                if($p==='wsl') { // WSL sections are page IDs or URLs, never inline HTML.
                    $post=get_post_meta($id,self::key($p,'changelog_post'),true);
                    $data=['post_type'=>'page','post_status'=>'publish','post_title'=>get_the_title($id).' changelog','post_content'=>$value];
                    if($post && get_post_type($post)==='page')$data['ID']=(int)$post;
                    $post=wp_insert_post($data,true);if(is_wp_error($post))throw new RuntimeException('Cannot save changelog page.');
                    self::put($id,self::key($p,'changelog_post'),$post);self::put($id,'_sl_changelog_url','');$value=(string)$post;
                }
            }else $value=sanitize_text_field($value);
            self::put($id,$key,$value);
        }
        if($p==='edd') {
            $required=get_post_meta($id,'_edd_sl_required_versions',true);$required=is_array($required)?$required:[];
            foreach(['requires_wp'=>'wp','requires_php'=>'php'] as $field=>$key)if($r->has_param($field))$required[$key]=(string)$r->get_param($field);
            self::put($id,'_edd_sl_required_versions',$required);
        }
        if($p==='fluent') {
            $settings=self::fcSettings($id); $old=$settings['version']??'';$settings['version']=$version;
            \FluentCart\App\Models\ProductMeta::updateOrCreate(['object_id'=>$id,'meta_key'=>'license_settings'],['meta_value'=>$settings]);
            if((string)(self::fcSettings($id)['version']??'')!==$version)throw new RuntimeException('Cannot save FluentCart license version.');
            if($old!==$version)do_action('fluent_cart_sl/product_version_updated',['product_id'=>$id,'version'=>$version,'previous_version'=>$old,'license_settings'=>$settings]);
        }
        if($p==='wsl') {self::put($id,'_uupd_current_version',$version);self::put($id,'_sl_last_updated',current_time('mysql'));}
    }
    public static function candidates($map,$version,$limit) {
        if($limit==='all')return [];
        $versions=array_filter(array_map('strval',array_keys($map)),static function($v)use($version){return $v!==$version;});
        usort($versions,static function($a,$b){return version_compare($b,$a)?:strcmp($b,$a);});return array_slice($versions,(int)$limit);
    }
    private static function references($value,$key) {if(is_array($value)){foreach($value as $v)if(self::references($v,$key))return true;return false;}return (is_int($value)||is_string($value)) && (string)$value===(string)$key;}
    private static function retain($p,$id,$version,$map) {
        $limit=self::limit($p,$id);$result=['previous_limit'=>$limit,'pruned_versions'=>[],'protected_versions'=>[],'warnings'=>[]];
        try {
            $present=$map;$missing=[];$rows=self::rows($p,$id);
            if($p!=='hoster')foreach($map as $v=>$entry) {
                if((string)$v===$version)continue;
                $exists=isset($rows[$entry['id']]);
                if($p==='edd') { $exists=false;foreach($rows as $row)if($row['file']===$entry['file'])$exists=true; }
                if(!$exists){unset($present[$v]);$missing[]=(string)$v;}
            }
            $candidates=$limit==='all'?[]:array_merge(self::candidates($present,$version,$limit),$missing);
            foreach($candidates as $previous) {
                $entry=$map[$previous];$rows=self::rows($p,$id);$key=(string)$entry['id'];$protected=false;
                if($p==='edd') { // EDD reindexes; locate the exact bridge-owned URL instead of trusting old keys.
                    $keys=[];foreach($rows as $k=>$row)if($row['file']===$entry['file'])$keys[]=$k;
                    if(count($keys)>1)$protected=true;$key=$keys?(string)$keys[0]:'';
                    if($key!=='' && ($key===(string)get_post_meta($id,'_edd_sl_upgrade_file_key',true) || $key===(string)get_post_meta($id,'_edd_default_file',true)))$protected=true;
                    $beta=get_post_meta($id,'_edd_sl_beta_files',true);if(self::references($beta,$entry['file']) || ($key!=='' && self::references($beta,$key)))$protected=true;
                    if($key!=='' && ($rows[$key]['condition']??'all')!=='all')$protected=true;
                } elseif($p==='wsl' && wc_get_product($id)->is_type('variable')) {
                    foreach(wc_get_product($id)->get_children() as $child){$cp=wc_get_product($child);if($cp && isset($cp->get_downloads()[$key]))$protected=true;}
                } elseif($p==='fluent') {
                    $settings=self::fcSettings($id);
                    if(self::references($settings['global_update_file']??'', $key)||self::references($settings['variations']??[], $key))$protected=true;
                } elseif($p==='hoster' && hoster_private_file_path($id)===$entry['file'])$protected=true;
                if($p==='wsl' && (string)array_key_first($rows)===$key)$protected=true;
                foreach($map as $v=>$other)if((string)$v!==$previous && $other['file']===$entry['file'])$protected=true;
                if($p!=='hoster' && isset($rows[$key]) && self::file($p,$rows[$key])!==$entry['file'])$protected=true;
                if($p==='fluent' && isset($rows[$key]) && $rows[$key]->driver!=='local')$protected=true;
                if($protected){$result['protected_versions'][]=$previous;continue;}
                if($p==='wsl') {unset($rows[$key]);$product=wc_get_product($id);$product->set_downloads($rows);$product->save();}
                elseif($p==='edd') {unset($rows[$key]);self::put($id,'edd_download_files',$rows);}
                elseif($p==='fluent' && isset($rows[$key])) {\FluentCart\App\Models\ProductDownload::query()->where('post_id',$id)->where('id',$key)->where('file_path',$entry['file'])->delete();if(isset(self::rows($p,$id)[$key]))throw new RuntimeException('Cannot retire download.');}
                unset($map[$previous]);self::put($id,self::key($p,'downloads'),$map);$result['pruned_versions'][]=$previous;
            }
        }catch(Throwable $e){$result['warnings'][]='Release saved, but retirement could not finish; check PHP logs and retry the ZIP publish.';}
        return $result;
    }
    public static function release($r,$provider=null) {
        $allowed=self::permission($r,$provider);if(is_wp_error($allowed))return $allowed;
        $target=self::target($r,$provider);if(is_wp_error($target))return $target;list($p,$id)=$target;
        $version=preg_replace('/^v/i','',trim((string)$r->get_param('version')));$mode=(string)($r->get_param('download_mode')?:'append');
        if(strlen($version)>64||!preg_match('/^[0-9][A-Za-z0-9._+\-]*$/D',$version)||!in_array($mode,['append','replace'],true))return new WP_Error('release_input','Invalid version or download_mode.',['status'=>400]);
        foreach(['requires_wp','tested_wp','requires_php'] as $field)if($r->has_param($field)&&!preg_match('/^[0-9.]*$/D',(string)$r->get_param($field)))return new WP_Error('release_input','Invalid '.$field,['status'=>400]);
        if($r->get_param('download_url'))return new WP_Error('release_package','This receiver accepts uploaded ZIPs; use native provider controls for external URLs.',['status'=>400]);
        if($p==='wsl' && $r->get_param('release_scope') && $r->get_param('release_scope')!=='product')return new WP_Error('release_scope','This native WSL receiver publishes to the product only.',['status'=>400]);
        $files=$r->get_file_params();$upload=$files['package']??null;
        $lock='uupd_release_lock_'.$p.'_'.$id;
        if(!add_option($lock,time(),'','no'))return new WP_Error('release_busy','Another publish is running. If interrupted, remove the product release lock option after checking no publish is active.',['status'=>409]);
        $published=false;
        try {
            self::validateProvider($p,$id);$map=self::map($p,$id);
            if($upload) {
                $owned=$map[$version]??null;$rows=self::rows($p,$id);
                if($owned && $p!=='edd' && $p!=='hoster' && isset($rows[$owned['id']]) && self::file($p,$rows[$owned['id']])!==$owned['file'])throw new RuntimeException('This version is attached to a manually edited file.');
                $stored=self::upload($p,$id,$version,(string)$r['slug'],$upload);
                if(is_wp_error($stored))throw new RuntimeException($stored->get_error_message());
                $map[$version]=self::publishFile($p,$id,$version,(string)$r['slug'],$stored,$map,$mode);
                self::put($id,self::key($p,'downloads'),$map);
            }elseif(!$map)throw new RuntimeException('The first API release requires a ZIP.');
            if(get_post_meta($id,'_uupd_plugin_slug',true)==='')self::put($id,'_uupd_plugin_slug',(string)$r['slug']);
            self::fields($p,$id,$version,$r);
            $post=['ID'=>$id];if($r->get_param('publish'))$post['post_status']='publish';
            $saved=wp_update_post($post,true);if(is_wp_error($saved))throw new RuntimeException('Cannot save product.');
            if($p==='hoster'){hoster_write_static_info($id);self::put($id,'_uupd_current_version',$version);}
            if($upload) {
                $entry=$map[$version];$rows=self::rows($p,$id);
                if($p==='edd') { if(($rows[0]['file']??'')!==$entry['file'] || (string)get_post_meta($id,'_edd_sl_upgrade_file_key',true)!=='0')throw new RuntimeException('EDD did not retain the primary update file.'); }
                elseif($p==='hoster') { if(hoster_private_file_path($id)!==$stored['path'])throw new RuntimeException('Hoster did not retain the private package.'); }
                elseif(!isset($rows[$entry['id']]) || self::file($p,$rows[$entry['id']])!==$entry['file'])throw new RuntimeException('Provider did not retain the uploaded package.');
            }
            $published=true;
            $retention=$upload && $mode==='append'?self::retain($p,$id,$version,$map):null;
            $response=new WP_REST_Response(['success'=>true,'id'=>$id,'download_id'=>$id,'slug'=>(string)$r['slug'],'version'=>$version,'download_mode'=>$mode,'retention'=>$retention],200);$response->header('Cache-Control','no-store');return $response;
        }catch(Throwable $e){return new WP_Error('release_failed',$e->getMessage(),['status'=>400,'publication_completed'=>$published]);}
        finally{delete_option($lock);}
    }
}
add_action('admin_notices',static function(){ $key='uupd_release_error_'.get_current_user_id();$message=get_transient($key);if($message){delete_transient($key);echo '<div class="notice notice-error"><p>'.esc_html($message).'</p></div>';}});
}

UUPD_Native_Release_Receiver::boot('fluent');
