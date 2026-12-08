<?php

namespace Githen\LaravelUpload;

use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Intervention\Image\ImageManager;

/**
 * 自动注册服务
 */
class UploadProvider extends ServiceProvider
{
    /**
     * 服务注册
     * @return void
     */
    public function register()
    {
        // 发布文件
        $this->updateFile();
    }

    /**
     * 服务启动
     * @return void
     */
    public function boot()
    {
        // 注册本身为上传实例
        $this->app->singleton('jiaoyu.upload', function () {
            return $this;
        });

        // 请求路由
        Route::middleware('web')->post('jiaoyu/upload/{param}', '\Githen\LaravelUpload\Controllers\UploadController@upload')
            ->name('jiaoyu.upload'); // 文件上传
    }

    /**
     * 发布文件
     * @return void
     */
    private function updateFile()
    {
        // 发布配置文件
        $this->publishes([__DIR__ . '/config/upload.php' => config_path('upload.php')]);
        $this->publishes([__DIR__ . '/js/uploadzone.js' => public_path('app-assets/js/scripts/forms/uploadzone.js')]);
    }

    /**
     * 文件移动
     * @param $from
     * @param $to
     * @return array
     */
    public function move($from, $to): array
    {
        $uploadObject = Storage::disk(config('upload.global.filesystem', 'localFile'));
        // 检测文件是否存在
        if (!$uploadObject->exists($from)) {
            return $this->message(1, '上传文件不存在');
        }

        // 获取文件名称
        $fileInfo = pathinfo($from);

        $d = explode('-', date("Y-y-m-d-H-i-s"));
        $d[] = time();
        $to = str_replace(["{yyyy}", "{yy}", "{mm}", "{dd}", "{hh}", "{ii}", "{ss}", "{time}"], $d, $to);

        // 移动文件
        $uploadObject->move($from, $to . '/' . $fileInfo['basename']);

        // 检测是否存在原文件
        $rawPath = $fileInfo['dirname'] . '/';
        $rawFile = $fileInfo['filename'] . '_raw.' . $fileInfo['extension'];
        if ($uploadObject->exists($rawPath . $rawFile)) {
            $uploadObject->move($rawPath . $rawFile, $to . '/' . $rawFile);
        }
        // 检测是否存在附件
        $thumbPath = $fileInfo['dirname'] . '/';
        $thumbFile = $fileInfo['filename'] . '_' . config('upload.global.thumb', 'thumb') . '.' . $fileInfo['extension'];
        if ($uploadObject->exists($thumbPath . $thumbFile)) {
            $uploadObject->move($thumbPath . $thumbFile, $to . '/' . $thumbFile);
        }

        return ['code' => 0, 'message' => '移动成功', 'path' => $to . '/' . $fileInfo['basename']];
    }

    /**
     * 删除文件
     * @param $file
     * @return array
     */
    public function delete($file): array
    {
        $uploadObject = Storage::disk(config('upload.global.filesystem', 'localFile'));
        // 检测文件是否存在
        if ($uploadObject->exists($file)) {
            $uploadObject->delete($file);
        }

        // 获取文件名称
        $fileInfo = pathinfo($file);

        // 检测是否存在附件
        $thumbPath = $fileInfo['dirname'] . '/';
        $thumbFile = $fileInfo['filename'] . '_' . config('upload.global.thumb', 'thumb') . '.' . $fileInfo['extension'];
        if ($uploadObject->exists($thumbPath . $thumbFile)) {
            $uploadObject->delete($thumbPath . $thumbFile);
        }

        return $this->message(0, '删除成功');
    }

    /**
     * 上传文件
     * @param $param
     * @return array
     */
    public function upload($param, $options = [])
    {
        $request = app('request');

        // 获取上传文件配置类型
        if (!$config = config('upload.' . $param, [])) {
            return $this->message(1, "获取上传文件配置失败：" . $param);
        }

        // 检测类型及大小
        // 请求没带文件（字段名不符 / 非 multipart 提交 / 超 post_max_size 被 PHP 丢弃）时
        // $request->file() 返回 null，多文件（file[]）时返回数组，后两种都不支持 ->isValid()，
        // 需在此拦掉，否则抛 Call to a member function isValid() on null 直接 500
        $fieldName = config('upload.global.name');
        $uploadFile = $request->file($fieldName);
        if (!$uploadFile instanceof UploadedFile) {
            return $this->message(1, '上传失败：未获取到上传文件：' . $fieldName);
        }
        if (!$uploadFile->isValid()) {
            return $this->message(1, '上传失败');
        }

        $extendsion = strtolower($uploadFile->getClientOriginalExtension());
        if ($extendsion === '') {
            return $this->message(1, '上传失败：无法识别文件类型，请检查文件扩展名');
        }
        if (empty($config['ext']) || !is_array($config['ext'])) {

            return $this->message(1, '获取上传文件配置失败：未配置允许的扩展名 ext：' . $param);
        }
        if (!in_array('.' . $extendsion, $config['ext'])) {
            return $this->message(1, '不支持的上传类型' . $extendsion);
        }
        $tmpSize = $request->input('dztotalfilesize', $request->input('size'));
        if ($tmpSize > $config['size'] * 1048576) {
            return $this->message(1, '文件大小超过上限：' . $config['size'] . 'MB');
        }

        // 分片上传中
        $tmpUid = $request->input('dzuuid', $request->input('uuid', microtime(true) . rand(0, 1000)));
        $fileName = md5($tmpUid) . '.' . $extendsion;

        // 检测存放目录
        $pathType = $request->input('is_tmp', false) ? 'tmp' : 'path';
        $path = ($config[$pathType] ?? config('upload.global.' . $pathType));

        if (isset($options['school_id'])) {
            $path = str_replace('{schoolId}', $options['school_id'], $path);
        }

        $d = explode('-', date("Y-y-m-d-H-i-s"));
        $d[] = time();
        $path = str_replace(["{yyyy}", "{yy}", "{mm}", "{dd}", "{hh}", "{ii}", "{ss}", "{time}"], $d, $path);

        // 初始化
        $uploadObject = Storage::disk(config('upload.global.filesystem', 'localFile'));
        if (!$uploadObject->exists($path)) {
            $uploadObject->putFileAs($path, $request->file(config('upload.global.name')), $fileName, 'public');
        } else {
            file_put_contents(
                $uploadObject->path($path . '/' . $fileName),
                $request->file(config('upload.global.name'))->get(),
                FILE_APPEND
            );
        }

        $data = [];
        $tmpChunks = $request->input('dztotalchunkcount', $request->input('chunks', 1));
        $tmpChunkIndex = $request->input('dzchunkindex', $request->input('chunk', 0));
        if ($tmpChunkIndex == $tmpChunks - 1) {
            $data = [
                'path' => '/' . trim($path . '/' . $fileName, DIRECTORY_SEPARATOR),
                'url' => $uploadObject->url($path . '/' . $fileName),
                'filename' => $uploadFile->getClientOriginalName(),
                'uid' => $tmpUid,
            ];
            // 图片类型生成缩略图
            if (Validator::make(['file' => new File($uploadObject->path($path . '/' . $fileName))], ['file' => 'image'])->passes()) {
                if (isset($config['is_raw']) && $config['is_raw']) {
                    $fileNameRaw = md5($tmpUid) . '_raw.' . $extendsion;
                    $uploadObject->copy($path . '/' . $fileName, $path . '/' . $fileNameRaw);
                }
                $memoryLimit = config('upload.global.memory_limit');
                if (!empty($memoryLimit)) {
                    ini_set('memory_limit', $memoryLimit);
                }
                $isResize = true;
                if ($extendsion == 'bmp') {
                    $gdInfo = gd_info();
                    $isResize = !empty($gdInfo['WebP Support']) && $gdInfo['WebP Support'] === true;
                } else if ($extendsion == 'gif') {
                    $isResize = false;
                }
                // 原图压缩
                if (isset($config['resize']) && count($config['resize']) == 2) {
                    if ($isResize) {
                        $originalPath = $uploadObject->path($path . '/' . $fileName);
                        $this->resizeImage($originalPath, $originalPath, $config['resize'][0], $config['resize'][1]);
                    }
                }

                // 生成缩略图
                if (isset($config['thumb_resize']) && count($config['thumb_resize']) == 2) {
                    $fileNameThumb = md5($tmpUid) . '_' . config('upload.global.thumb', 'thumb') . '.' . $extendsion;
                    if ($isResize) {
                        $this->resizeImage(
                            $uploadObject->path($path . '/' . $fileName),
                            $uploadObject->path($path . '/' . $fileNameThumb),
                            $config['thumb_resize'][0],
                            $config['thumb_resize'][1]
                        );
                    } else {
                        $uploadObject->copy($path . '/' . $fileName, $path . '/' . $fileNameThumb);
                    }
                    $data['path_' . config('upload.global.thumb', 'thumb')] = '/' . trim($path . '/' . $fileNameThumb, DIRECTORY_SEPARATOR);
                    $data['url_' . config('upload.global.thumb', 'thumb')] = $uploadObject->url($path . '/' . $fileNameThumb);
                }
            }
        }

        return $this->message(0, '上传成功', $data);
    }

    /**
     * 图片等比缩放（小图不放大），同时兼容 intervention/image v2 与 v3
     *
     * @param string $source 源图片路径
     * @param string $destination 目标图片路径（与原图相同则覆盖原图）
     * @param int|string $width 目标宽度
     * @param int|string $height 目标高度
     * @return void
     */
    private function resizeImage(string $source, string $destination, $width, $height): void
    {
        // intervention/image v3：ImageManager::read() + scaleDown()（等比缩放，小图不放大）
        if (method_exists(ImageManager::class, 'read')) {
            // 注意：必须用位置参数 —— 命名参数（width: / height:）是 PHP 8.0 语法，
            // 会让整个文件在 PHP 7.3/7.4 下 Parse error（L6 项目直接崩溃）
            ImageManager::gd()->read($source)->scaleDown($width, $height)->save($destination);

            return;
        }

        // intervention/image v2：Image::make() + aspectRatio() + upsize()
        \Intervention\Image\Facades\Image::make($source)->resize($width, $height, function ($constraint) {
            $constraint->aspectRatio(); // 按比例调整图片大小
            $constraint->upsize(); // 原图小于目标尺寸时保持原样
        })->save($destination);
    }

    /**
     * 返回数据结构
     * @param $code
     * @param $message
     * @param $data
     * @return array
     */
    private function message($code, $message, $data = []): array
    {
        return ['code' => $code, 'message' => $message, 'data' => $data];
    }
}
