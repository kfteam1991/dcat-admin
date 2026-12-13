<?php

namespace Dcat\Admin\Tests\Unit;

use Dcat\Admin\Form;
use Dcat\Admin\Form\Concerns\HasFiles;
use Dcat\Admin\Form\Field;
use Dcat\Admin\Form\Field\File;
use Dcat\Admin\Form\Field\Image;
use Dcat\Admin\Form\Field\MultipleFile;
use Dcat\Admin\Form\Field\MultipleImage;
use Dcat\Admin\Support\UploadedFileRegistry;
use Illuminate\Http\Request;

class UploadFileOwnershipTest extends TestCase
{
    /**
     * @param  Field  $field
     * @return Field
     */
    protected function attachModelForm(Field $field, bool $creating = false)
    {
        $form = $this->createStub(Form::class);
        $form->method('isCreating')->willReturn($creating);

        $field->setForm($form);

        return $field;
    }

    protected function callPrepare(Field $field, $value)
    {
        return $field->prepare($value);
    }

    public function test_registry_remembers_paths_and_urls_in_session()
    {
        UploadedFileRegistry::remember(['files/a.txt', 'http://localhost/uploads/files/b.txt']);

        $this->assertTrue(UploadedFileRegistry::has('files/a.txt'));
        $this->assertTrue(UploadedFileRegistry::has('/files/a.txt'));
        $this->assertTrue(UploadedFileRegistry::has('http://localhost/uploads/files/b.txt'));
        $this->assertFalse(UploadedFileRegistry::has('files/c.txt'));
        $this->assertFalse(UploadedFileRegistry::has(['files/a.txt']));

        UploadedFileRegistry::forget('files/a.txt');
        $this->assertFalse(UploadedFileRegistry::has('files/a.txt'));
    }

    public function test_registry_is_capped()
    {
        $paths = [];
        for ($i = 0; $i < UploadedFileRegistry::MAX_ENTRIES + 20; $i++) {
            $paths[] = "files/{$i}.txt";
        }

        UploadedFileRegistry::remember($paths);

        $this->assertCount(UploadedFileRegistry::MAX_ENTRIES, $this->app['request']->session()->get(UploadedFileRegistry::SESSION_KEY));
        $this->assertFalse(UploadedFileRegistry::has('files/0.txt'));
        $this->assertTrue(UploadedFileRegistry::has('files/'.(UploadedFileRegistry::MAX_ENTRIES + 19).'.txt'));
    }

    public function test_registry_remembers_paths_from_upload_responses()
    {
        UploadedFileRegistry::rememberFromResponse(\Dcat\Admin\Admin::json(['id' => 'files/x.txt', 'url' => 'http://localhost/uploads/files/x.txt']));
        UploadedFileRegistry::rememberFromResponse(['id' => 'files/y.txt']);
        UploadedFileRegistry::rememberFromResponse(new \Illuminate\Http\JsonResponse(['data' => ['id' => 'files/z.txt']]));

        $this->assertTrue(UploadedFileRegistry::has('files/x.txt'));
        $this->assertTrue(UploadedFileRegistry::has('files/y.txt'));
        $this->assertTrue(UploadedFileRegistry::has('files/z.txt'));
    }

    public function test_response_uploaded_registers_the_path()
    {
        $field = new File('attachment');
        $field->responseUploaded('files/up.txt', 'http://localhost/uploads/files/up.txt');

        $this->assertTrue(UploadedFileRegistry::has('files/up.txt'));
    }

    public function test_can_delete_only_owned_paths_inside_directory()
    {
        $field = new File('attachment');
        $field->setOriginal(['attachment' => 'files/own.txt']);
        UploadedFileRegistry::remember('files/new.txt');

        $this->assertTrue($field->canDeletePath('files/own.txt'));
        $this->assertTrue($field->canDeletePath('http://localhost/uploads/files/own.txt'));
        $this->assertTrue($field->canDeletePath('files/new.txt'));

        // 同目录下其他记录的文件
        $this->assertFalse($field->canDeletePath('files/other.txt'));
        // 目录外与目录穿越
        $this->assertFalse($field->canDeletePath('images/own.txt'));
        $this->assertFalse($field->canDeletePath('files/../.env'));
        $this->assertFalse($field->canDeletePath(['files/own.txt']));
    }

    public function test_default_value_is_not_deletable()
    {
        $field = new File('attachment');
        $field->default('files/default.txt');

        $this->assertFalse($field->canDeletePath('files/default.txt'));
    }

    public function test_without_session_falls_back_to_directory_check()
    {
        $this->setRequest([], false);

        $field = new File('attachment');

        $this->assertTrue($field->canDeletePath('files/any.txt'));
        $this->assertFalse($field->canDeletePath('images/any.txt'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider("multipleFieldClasses")]
    public function test_edit_page_cannot_delete_files_of_other_records($class, $directory)
    {
        $own = $this->putDiskFile("{$directory}/own.png");
        $other = $this->putDiskFile("{$directory}/other.png");

        $field = $this->attachModelForm(new $class('photos'));
        $field->setOriginal(['photos' => [$own]]);

        $this->setRequest([Field::FILE_DELETE_FLAG => $other]);
        $value = $this->callPrepare($field, null);

        $this->assertTrue($this->diskFileExists($other), 'File of another record must not be deleted');
        $this->assertSame([$own], $value);

        $this->setRequest([Field::FILE_DELETE_FLAG => $own]);
        $value = $this->callPrepare($field, null);

        $this->assertFalse($this->diskFileExists($own));
        $this->assertSame([], $value);
    }

    public static function multipleFieldClasses()
    {
        return [
            'MultipleFile'  => [MultipleFile::class, 'files'],
            'MultipleImage' => [MultipleImage::class, 'images'],
        ];
    }

    public function test_submitted_path_of_other_record_is_rejected_by_validator()
    {
        $field = $this->attachModelForm(new File('attachment'));
        $field->setOriginal(['attachment' => 'files/own.txt']);

        $validator = $field->getValidator(['attachment' => 'files/other.txt']);
        $this->assertNotFalse($validator);
        $this->assertTrue($validator->fails());
        $this->assertSame(
            trans('admin.uploader.invalid_file_path'),
            $validator->errors()->first('attachment')
        );

        // 原有文件、当前会话上传的文件均可提交
        $this->assertFalse($field->getValidator(['attachment' => 'files/own.txt']));

        UploadedFileRegistry::remember('files/new.txt');
        $this->assertFalse($field->getValidator(['attachment' => 'files/new.txt']));
    }

    public function test_multiple_field_validator_rejects_any_forged_path()
    {
        $field = $this->attachModelForm(new MultipleFile('attachments'));
        $field->setOriginal(['attachments' => ['files/a.txt']]);
        UploadedFileRegistry::remember('files/b.txt');

        $this->assertFalse($field->getValidator(['attachments' => ['files/a.txt', 'files/b.txt']]));

        $validator = $field->getValidator(['attachments' => ['files/a.txt', 'files/victim.txt']]);
        $this->assertTrue($validator->fails());
    }

    public function test_forged_path_cannot_be_attached_and_then_deleted()
    {
        $own = $this->putDiskFile('files/own.txt');
        $victim = $this->putDiskFile('files/victim.txt');

        // 第一步：把其他记录的文件路径提交到本记录（绕过前端直接请求）
        $field = $this->attachModelForm(new File('attachment'));
        $field->setOriginal(['attachment' => $own]);
        $this->setRequest(['attachment' => $victim]);

        $saved = $this->callPrepare($field, $victim);

        $this->assertSame($own, $saved, 'Forged path must not be saved');
        $this->assertTrue($this->diskFileExists($own), 'Original must be kept when the submitted path is rejected');
        $this->assertTrue($this->diskFileExists($victim));
    }

    public function test_multiple_field_filters_forged_paths_on_save()
    {
        $a = $this->putDiskFile('files/a.txt');
        $victim = $this->putDiskFile('files/victim.txt');

        $field = $this->attachModelForm(new MultipleFile('attachments'));
        $field->setOriginal(['attachments' => [$a]]);
        $this->setRequest(['attachments' => [$a, $victim]]);

        $this->assertSame([$a], $this->callPrepare($field, [$a, $victim]));
        $this->assertTrue($this->diskFileExists($a));
        $this->assertTrue($this->diskFileExists($victim));

        // 逗号分隔字符串提交形式同样应过滤伪造路径
        $this->setRequest(['attachments' => "{$a},{$victim}"]);
        $this->assertSame([$a], $this->callPrepare($field, "{$a},{$victim}"));
        $this->assertTrue($this->diskFileExists($a));
        $this->assertTrue($this->diskFileExists($victim));
    }

    public function test_replacing_with_uploaded_file_still_deletes_old_file()
    {
        $old = $this->putDiskFile('files/old.txt');
        $new = $this->putDiskFile('files/new.txt');
        UploadedFileRegistry::remember($new);

        $field = $this->attachModelForm(new File('attachment'));
        $field->setOriginal(['attachment' => $old]);
        $this->setRequest(['attachment' => $new]);

        $this->assertSame($new, $this->callPrepare($field, $new));
        $this->assertFalse($this->diskFileExists($old));
        $this->assertTrue($this->diskFileExists($new));
    }

    public function test_value_set_by_developer_outside_request_is_kept()
    {
        $field = $this->attachModelForm(new File('attachment'));
        $this->setRequest(['attachment' => '']);

        $this->assertSame('files/generated.txt', $this->callPrepare($field, 'files/generated.txt'));
    }

    public function test_default_value_can_be_submitted()
    {
        $field = $this->attachModelForm(new Image('avatar'), true);
        $field->default('images/default.png');

        $this->assertFalse($field->getValidator(['avatar' => 'images/default.png']));

        // 编辑页默认值不生效（与 Field::default() 行为一致），只能提交原有文件
        $field = $this->attachModelForm(new Image('avatar'));
        $field->default('images/default.png');

        $this->assertTrue($field->getValidator(['avatar' => 'images/default.png'])->fails());
    }

    public function test_widget_forms_and_disabled_config_skip_path_verification()
    {
        $widgetField = new File('attachment');
        $this->assertFalse($widgetField->getValidator(['attachment' => 'files/whatever.txt']));

        config(['admin.upload.verify_submitted_paths' => false]);
        $field = $this->attachModelForm(new File('attachment'));
        $this->assertFalse($field->getValidator(['attachment' => 'files/whatever.txt']));
    }

    public function test_create_page_can_only_delete_files_uploaded_in_this_session()
    {
        $mine = $this->putDiskFile('files/mine.txt');
        $other = $this->putDiskFile('files/other.txt');
        UploadedFileRegistry::remember($mine);

        $field = new File('attachment');

        $form = new class($field) {
            use HasFiles;

            public $request;

            protected $testField;

            public function __construct($field)
            {
                $this->testField = $field;
            }

            public function findFieldByName(?string $column)
            {
                return $column === 'attachment' ? $this->testField : null;
            }

            public function response()
            {
                return new class {
                    public $status;

                    public function status($status)
                    {
                        $this->status = $status;

                        return $this;
                    }

                    public function message($message)
                    {
                        return $this;
                    }

                    public function send()
                    {
                        return $this->status;
                    }
                };
            }

            protected function callFileDeleting()
            {
            }

            protected function callFileDeleted()
            {
            }

            public function run(array $input)
            {
                return $this->deleteFileWhenCreating($input);
            }
        };

        $input = [Field::FILE_DELETE_FLAG => 1, '_column' => 'attachment'];

        $this->assertFalse($form->run($input + ['key' => $other]));
        $this->assertTrue($this->diskFileExists($other));

        $this->assertFalse($form->run($input + ['key' => '../.env']));

        $this->assertTrue($form->run($input + ['key' => $mine]));
        $this->assertFalse($this->diskFileExists($mine));
        $this->assertFalse(UploadedFileRegistry::has($mine), 'Deleted file should be removed from the registry');
    }

    public function test_file_delete_without_column_does_not_error()
    {
        $form = new class {
            use HasFiles;

            public $request;

            public function run(array $input)
            {
                return $this->handleFileDelete($input);
            }
        };
        $form->request = Request::create('/', 'POST', [Field::FILE_DELETE_FLAG => 1, 'key' => 'files/a.txt']);

        $result = $form->run([Field::FILE_DELETE_FLAG => 1, 'key' => 'files/a.txt']);

        $this->assertSame([Field::FILE_DELETE_FLAG => 'files/a.txt'], $result);
    }
}
