<?php

namespace Dcat\Admin\Form\Concerns;

use Dcat\Admin\Contracts\FieldsCollection;
use Dcat\Admin\Contracts\UploadField as UploadFieldInterface;
use Dcat\Admin\Form\Builder;
use Dcat\Admin\Form\Field;
use Dcat\Admin\Form\NestedForm;
use Dcat\Admin\Support\UploadedFileRegistry;
use Dcat\Admin\Support\WebUploader;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * @property Builder $builder
 */
trait HasFiles
{
    /**
     * 文件上传操作.
     *
     * @param  array  $data
     * @return Response|void
     */
    protected function handleUploadFile($data)
    {
        $column = $data['upload_column'] ?? null;
        $uploader = app('admin.web-uploader');
        $file = $uploader->getUploadedFile();

        // 分块上传尚未全部完成时 getUploadedFile() 返回 false，不可回退读取残缺分块对象
        if ($file === false) {
            return $this->response()->status(true)->send();
        }

        if ($file === null) {
            $file = $data[WebUploader::FILE_NAME] ?? null;
        }

        if (! $column || ! $file instanceof UploadedFile) {
            return;
        }

        $relation = $data['_relation'] ?? null;

        if (empty($relation)) {
            $field = $this->findFieldByName($column);
        } else {
            // hasMany表单文件上传
            $relation = is_array($relation) ? ($relation[0] ?? '') : explode(',', (string) $relation)[0];

            $field = $this->getFieldByRelationName($relation, $column);
        }

        if ($field && $field instanceof UploadFieldInterface) {
            try {
                if ($results = $this->callUploading($field, $file)) {
                    UploadedFileRegistry::rememberFromResponse($results);

                    return $this->sendResponse($results);
                }

                $response = $field->upload($file);

                if ($results = $this->callUploaded($field, $file, $response)) {
                    UploadedFileRegistry::rememberFromResponse($results);

                    return $this->sendResponse($results);
                }

                return $response;
            } finally {
                $uploader->deleteTemporaryFile();
            }
        }
    }

    /**
     * 根据字段名称查找字段.
     *
     * @param  string|null  $column
     * @return Field|null
     */
    public function findFieldByName(?string $column)
    {
        if ($field = $this->builder->field($column)) {
            return $field;
        }

        $columns = explode('.', $column);
        $field = $this->builder;
        foreach ($columns as $column) {
            if ($field instanceof FieldsCollection) {
                $field = $field->field($column);
            }
        }

        return $field;
    }

    /**
     * 新增页面删除文件.
     *
     * @param  array  $input
     * @return \Illuminate\Http\JsonResponse
     */
    protected function deleteFileWhenCreating(array $input)
    {
        if (!array_key_exists(Field::FILE_DELETE_FLAG, $input)) {
            return;
        }

        $column = $input['_column'] ?? null;
        $filePath = $input['key'] ?? null;
        $relation = $input['_relation'] ?? null;

        if (! $column || ! $filePath) {
            return;
        }

        if (empty($relation)) {
            $field = $this->findFieldByName($column);
        } else {
            $relationName = is_array($relation) ? ($relation[0] ?? '') : explode(',', (string) $relation)[0];
            $field = $this->getFieldByRelationName($relationName, $column);
        }

        if ($field && $field instanceof UploadFieldInterface) {
            // 只允许删除该字段上传目录下的文件，防止创建表单时越权删除任意文件
            $paths = array_filter((array) $filePath, 'is_string');

            if (empty($paths)) {
                return $this->response()->status(false)->message('Invalid file path.')->send();
            }

            if (method_exists($field, 'canDeletePath')) {
                foreach ($paths as $path) {
                    if (! $field->canDeletePath($path)) {
                        return $this->response()->status(false)->message('Invalid file path.')->send();
                    }
                }
            }

            $this->deleteFile($field, $paths);

            if (method_exists($field, 'forgetUploadedPaths')) {
                $field->forgetUploadedPaths($paths);
            } else {
                UploadedFileRegistry::forget($paths);
            }

            return $this
                ->response()
                ->status(true)
                ->send();
        }
    }

    /**
     * 删除文件.
     *
     * @param  UploadFieldInterface|Field  $field
     * @param  array  $input
     */
    protected function deleteFile(UploadFieldInterface $field, $input = null)
    {
        if ($input) {
            if (
                is_string($input)
                || (is_array($input) && !Arr::isAssoc($input))
            ) {
                $input = [$field->column() => $input];
            }

            $field->setOriginal($input);
        }

        if ($this->callFileDeleting($field) === false) {
            return;
        }

        $field->destroy();

        $this->callFileDeleted($field);
    }

    /**
     * 获取hasMany的子表单字段.
     *
     * @param  string  $relation
     * @param  string  $column
     * @return mixed
     */
    public function getFieldByRelationName($relation, $column)
    {
        $relation = $this->findFieldByName($relation);
        if ($relation) {
            if ($relation instanceof Field\HasMany) {
                return $relation->buildNestedForm()->fields()->first(function ($field) use ($column) {
                    return $field->column() === $column;
                });
            } elseif ($relation instanceof Field\Embeds) {
                return $relation->field($column);
            }
        }
    }

    /**
     * 根据传入数据删除文件.
     *
     * @param  array  $input
     * @param  bool  $forceDelete
     */
    public function deleteFiles($input, $forceDelete = false)
    {
        // If it's a soft delete, the files in the data will not be deleted.
        if (!$forceDelete && $this->isSoftDeletes) {
            return;
        }

        $this->builder
            ->fields()
            ->filter(function ($field) {
                return $field instanceof UploadFieldInterface;
            })
            ->each(function (UploadFieldInterface $field) use ($input) {
                $this->deleteFile($field, $input);
            });
    }

    /**
     * @param  array  $input
     * @return array
     */
    protected function handleFileDelete(array $input = [])
    {
        if (!array_key_exists(Field::FILE_DELETE_FLAG, $input)) {
            return $input;
        }

        $input[Field::FILE_DELETE_FLAG] = $input['key'] ?? null;

        if (empty($input['_column']) || ! is_string($input['_column'])) {
            // 缺少字段名时无法定位要删除的文件，只保留删除标记，避免 Undefined array key 导致 500
            $input = Arr::only($input, [Field::FILE_DELETE_FLAG]);

            $this->request->replace($input);

            return $input;
        }

        if (!empty($input['_column'])) {
            if (empty($input['_relation'])) {
                $input[$input['_column']] = '';
            } else {
                $relationParts = is_array($input['_relation'])
                    ? $input['_relation']
                    : explode(',', (string) $input['_relation']);
                $relation = $relationParts[0] ?? null;
                $relationKey = $relationParts[1] ?? null;
                $relationField = $relation ? $this->builder()->field($relation) : null;

                if ($relation && $relationField) {
                    $keyName = $relationField->getKeyName();

                    $input[$relation] = [
                        $relationKey => [
                            $keyName => $relationKey,
                            $input['_column'] => '',
                            NestedForm::REMOVE_FLAG_NAME => null,
                        ],
                    ];
                }
            }
        }

        $fields = [Field::FILE_DELETE_FLAG, $input['_column']];

        if (isset($relation)) {
            $fields[] = $relation;
        }

        $input = Arr::only($input, $fields);

        $this->request->replace($input);

        return $input;
    }
}
