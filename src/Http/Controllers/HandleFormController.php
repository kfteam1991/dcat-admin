<?php

namespace Dcat\Admin\Http\Controllers;

use Dcat\Admin\Admin;
use Dcat\Admin\Exception\AdminException;
use Dcat\Admin\Form\Field\Embeds;
use Dcat\Admin\Form\Field\File;
use Dcat\Admin\Form\Field\HasMany;
use Dcat\Admin\Http\JsonResponse;
use Dcat\Admin\Traits\HasUploadedFile;
use Dcat\Admin\Widgets\Form;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class HandleFormController
{
    use HasUploadedFile;

    public function handle(Request $request)
    {
        $form = $this->resolveForm($request);

        if (! $form->passesAuthorization()) {
            return $form->failedAuthorization();
        }

        $form->form();

        if ($errors = $form->validate($request)) {
            return $form->validationErrorsResponse($errors);
        }

        $input = $form->sanitize($request->all());

        return $this->sendResponse($form->handle($input));
    }

    public function uploadFile(Request $request)
    {
        $form = $this->resolveForm($request);

        // 校验表单访问权限，防止未授权用户绕过 authorize() 上传文件
        if (! $form->passesAuthorization()) {
            return $form->failedAuthorization();
        }

        $form->form();

        $field = $this->getField($request, $form);

        if (! $field instanceof File) {
            throw new AdminException('Invalid upload field.');
        }

        $file = $this->file();

        // 分块上传尚未合并完成时返回成功响应等待后续分块，避免向 upload() 传入 false 触发 TypeError
        if ($file === false) {
            return Admin::json(['status' => true]);
        }

        if (! $file instanceof UploadedFile) {
            return $this->responseErrorMessage('Invalid upload file.');
        }

        try {
            return $field->upload($file);
        } finally {
            $this->uploader()->deleteTemporaryFile();
        }
    }

    /**
     * @param  Request  $request
     * @param $form
     * @return File
     */
    protected function getField(Request $request, $form)
    {
        $column = $this->uploader()->upload_column ?: $request->get('_column');

        if (! $relation = $request->get('_relation')) {
            return $form->field($column);
        }

        $relation = is_array($relation) ? current($relation) : $relation;

        $relationField = $form->field($relation);

        if (! $relationField) {
            return;
        }

        if ($relationField instanceof HasMany) {
            return $relationField->buildNestedForm()->field($column);
        }
        if ($relationField instanceof Embeds) {
            return $relationField->field($column);
        }
    }

    public function destroyFile(Request $request)
    {
        $form = $this->resolveForm($request);

        // 校验表单访问权限，防止未授权用户绕过 authorize() 删除文件
        if (! $form->passesAuthorization()) {
            return $form->failedAuthorization();
        }

        $form->form();

        $field = $this->getField($request, $form);

        if (! $field instanceof File) {
            throw new AdminException('Invalid upload field.');
        }

        $paths = array_filter((array) $request->input('key'), 'is_string');

        if (! $paths) {
            return $this->responseErrorMessage('Invalid file path.');
        }

        // 工具表单的已有文件来自 default() 数据，填充后字段才能识别哪些文件属于该表单
        if (is_callable([$form, 'default']) && is_array($data = $form->default())) {
            $field->setOriginal($data);
        }

        // 只允许删除该字段上传目录下、且属于该表单已有数据或当前会话刚上传的文件
        foreach ($paths as $path) {
            if (! $field->canDeletePath($path)) {
                return $this->responseErrorMessage('Invalid file path.');
            }
        }

        $field->deleteFile($paths);

        $field->forgetUploadedPaths($paths);

        return $this->responseDeleted();
    }

    /**
     * @param  Request  $request
     * @return Form
     *
     * @throws AdminException
     */
    protected function resolveForm(Request $request)
    {
        if (! $request->has(Form::REQUEST_NAME)) {
            throw new AdminException('Invalid form request.');
        }

        $formClass = $request->input(Form::REQUEST_NAME);

        // 先校验类型再实例化，防止通过请求参数实例化任意类
        if (! is_string($formClass) || ! class_exists($formClass) || ! is_subclass_of($formClass, Form::class)) {
            throw new AdminException('Form does not exist.');
        }

        /** @var Form $form */
        $form = app($formClass);

        if (! method_exists($form, 'handle')) {
            throw new AdminException("Form method {$formClass}::handle() does not exist.");
        }

        return $form;
    }

    protected function sendResponse($response)
    {
        if ($response instanceof JsonResponse) {
            return $response->send();
        }

        return $response;
    }
}
