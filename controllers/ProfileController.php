<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Achievement;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\User;
use App\Services\Clock;
use App\Services\GamificationService;
use App\Services\StreakService;

final class ProfileController extends Controller
{
    /** GET /api/profile — профиль, настройки и сводная статистика. */
    public function show(Request $request): Response
    {
        return Response::json($this->payload($request->userId()));
    }

    /** PUT /api/profile — имя, фамилия, email. */
    public function update(Request $request): Response
    {
        $userId = $request->userId();
        $data = $this->validate($request, [
            'first_name' => 'required|string|min:2|max:60',
            'last_name'  => 'nullable|string|max:60',
            'email'      => 'required|email|max:190',
        ]);

        $users = new User();
        if ($users->emailExists($data['email'], $userId)) {
            throw HttpException::unprocessable('Этот email уже используется', ['email' => ['Email: адрес занят другим пользователем']]);
        }
        $users->updateProfile($userId, $data);

        return Response::json($this->payload($userId), 200, 'Профиль обновлён');
    }

    /** PUT /api/profile/password */
    public function password(Request $request): Response
    {
        $userId = $request->userId();
        $data = $this->validate($request, [
            'current_password' => 'required|string|max:255',
            'new_password'     => 'required|password',
        ]);

        $users = new User();
        if (!password_verify($data['current_password'], (string) $users->passwordHash($userId))) {
            throw HttpException::unprocessable('Текущий пароль указан неверно', ['current_password' => ['Текущий пароль: неверный пароль']]);
        }
        if (hash_equals($data['current_password'], $data['new_password'])) {
            throw HttpException::unprocessable('Новый пароль совпадает с текущим', ['new_password' => ['Новый пароль: должен отличаться от текущего']]);
        }

        $users->updatePassword($userId, $data['new_password']);
        session_regenerate_id(true);

        return Response::json(null, 200, 'Пароль изменён');
    }

    /** PUT /api/profile/settings — тема, часовой пояс, уведомления. */
    public function settings(Request $request): Response
    {
        $data = $this->validate($request, [
            'theme'                 => 'sometimes|in:light,dark,system',
            'timezone'              => 'sometimes|timezone',
            'notify_reminders'      => 'sometimes|boolean',
            'notify_achievements'   => 'sometimes|boolean',
            'notify_weekly_summary' => 'sometimes|boolean',
        ]);

        if ($data === []) {
            throw HttpException::unprocessable('Нет данных для сохранения');
        }
        (new User())->updateSettings($request->userId(), $data);

        return Response::json($this->payload($request->userId()), 200, 'Настройки сохранены');
    }

    /**
     * POST /api/profile/avatar (multipart/form-data, поле avatar)
     * Изображение проверяется по содержимому, обрезается до квадрата 256×256
     * и перекодируется в JPEG — это удаляет метаданные и любой встроенный код.
     */
    public function uploadAvatar(Request $request): Response
    {
        $userId = $request->userId();
        $file = $request->files['avatar'] ?? null;

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw HttpException::unprocessable('Файл не загружен', ['avatar' => ['Аватар: выберите изображение']]);
        }
        if ($file['size'] > Config::get('app.uploads.avatar_max_size')) {
            throw HttpException::unprocessable('Файл слишком большой', ['avatar' => ['Аватар: максимум 2 МБ']]);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
            'image/png'  => @imagecreatefrompng($file['tmp_name']),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false,
            default      => false,
        };
        if ($image === false) {
            throw HttpException::unprocessable('Неподдерживаемый формат', ['avatar' => ['Аватар: допустимы JPEG, PNG или WebP']]);
        }

        $size = min(imagesx($image), imagesy($image));
        $square = imagecreatetruecolor(256, 256);
        imagefill($square, 0, 0, imagecolorallocate($square, 255, 255, 255));
        imagecopyresampled(
            $square, $image, 0, 0,
            (int) ((imagesx($image) - $size) / 2), (int) ((imagesy($image) - $size) / 2),
            256, 256, $size, $size
        );

        $dir = Config::get('app.uploads.avatar_dir');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $name = $userId . '-' . bin2hex(random_bytes(8)) . '.jpg';
        imagejpeg($square, $dir . '/' . $name, 88);
        imagedestroy($image);
        imagedestroy($square);

        $users = new User();
        $this->deleteAvatarFile($users->findWithSettings($userId)['avatar_path'] ?? null);
        $users->setAvatar($userId, Config::get('app.uploads.avatar_url') . '/' . $name);

        return Response::json($this->payload($userId), 200, 'Аватар обновлён');
    }

    /** DELETE /api/profile/avatar */
    public function deleteAvatar(Request $request): Response
    {
        $users = new User();
        $this->deleteAvatarFile($request->user['avatar_path'] ?? null);
        $users->setAvatar($request->userId(), null);
        return Response::json($this->payload($request->userId()), 200, 'Аватар удалён');
    }

    private function deleteAvatarFile(?string $path): void
    {
        if ($path === null) {
            return;
        }
        $file = Config::get('app.uploads.avatar_dir') . '/' . basename($path);
        if (is_file($file)) {
            unlink($file);
        }
    }

    private function payload(int $userId): array
    {
        $user = (new User())->findWithSettings($userId);
        $logs = new HabitLog();
        $today = Clock::today($user['timezone']);
        $streak = StreakService::activity($logs->activeDates($userId, $today), $today);

        return [
            'user'  => User::present($user),
            'level' => GamificationService::levelInfo((int) $user['xp']),
            'stats' => [
                'active_habits'     => (new Habit())->countForUser($userId, false),
                'total_habits'      => (new Habit())->countForUser($userId),
                'total_completions' => $logs->totalCompletions($userId),
                'achievements'      => (new Achievement())->countUnlocked($userId),
                'current_streak'    => $streak['current'],
                'longest_streak'    => $streak['longest'],
                'days_with_us'      => max(1, Clock::diffDays(Clock::localDate($user['created_at'], $user['timezone']), $today) + 1),
            ],
        ];
    }
}
