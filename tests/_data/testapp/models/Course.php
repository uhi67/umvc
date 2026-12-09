<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

namespace app\models;

use DateTime;
use educalliance\umvc\Model;
use Exception;

/**
 * Test model of the `course` table (see migrations)
 *
 * @property int $id
 * @property string $title
 * @property int|null $teacher_id
 * @property string|DateTime|null $deadline
 * @property int|null $created_by
 * @property string $created_at
 * @property int|null $updated_by
 * @property string $updated_at
 *
 * @property-read User|null $teacher
 */
class Course extends Model
{
    public static function rules(): array
    {
        return [
            'title' => ['mandatory', ['length', 1, 255]],
            'deadline' => ['nullable', 'date'],
            'teacher_id' => [['references', User::class]],
        ];
    }

    public static function attributeLabels(): array
    {
        return [
            'title' => 'Course Title',
        ];
    }

    /**
     * The referenced teacher (accessible as `teacher` property and in `teacher.name` compositions)
     *
     * @throws Exception
     */
    public function getTeacher(): ?User
    {
        return User::getOne($this->teacher_id); // null if teacher_id is null
    }
}
