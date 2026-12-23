#!/usr/bin/env bash
# =====================================================================
#  Интеграционный тест REST API HabitFlow.
#  Требует запущенный API и импортированные schema.sql + seed.sql.
#    API_URL=http://localhost:8000/api bash backend/tests/api_test.sh
#  Тест создаёт временного пользователя и проверяет основные сценарии.
# =====================================================================
set -u
API="${API_URL:-http://localhost:8000/api}"
JAR="$(mktemp)"
ADMIN_JAR="$(mktemp)"
PASS=0
FAIL=0
command -v jq >/dev/null || { echo "Нужна утилита jq"; exit 1; }

ok()   { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
bad()  { FAIL=$((FAIL + 1)); printf '  \033[31m✗\033[0m %s\n    %s\n' "$1" "$2"; }

# req METHOD PATH [JSON] [JAR] — печатает "STATUS<TAB>BODY"
req() {
  local method=$1 path=$2 body=${3:-} jar=${4:-$JAR}
  local token
  token=$(curl -s -b "$jar" -c "$jar" "$API/auth/csrf" | jq -r '.data.csrf_token')
  if [ -n "$body" ]; then
    curl -s -o /tmp/hf_body -w '%{http_code}' -b "$jar" -c "$jar" -X "$method" \
      -H 'Content-Type: application/json' -H "X-CSRF-Token: $token" -d "$body" "$API$path"
  else
    curl -s -o /tmp/hf_body -w '%{http_code}' -b "$jar" -c "$jar" -X "$method" \
      -H "X-CSRF-Token: $token" "$API$path"
  fi
}
body() { cat /tmp/hf_body; }

expect() { # expect "описание" ожидаемый_статус фактический_статус
  if [ "$2" = "$3" ]; then ok "$1"; else bad "$1" "ожидался $2, получен $3: $(body | head -c 300)"; fi
}

echo "▸ Безопасность"
code=$(curl -s -o /tmp/hf_body -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{}' "$API/auth/login")
expect "POST без CSRF-токена отклоняется (403)" 403 "$code"
code=$(curl -s -o /tmp/hf_body -w '%{http_code}' "$API/habits")
expect "Защищённый маршрут без сессии → 401" 401 "$code"
code=$(curl -s -o /dev/null -w '%{http_code}' -X OPTIONS -H 'Origin: http://localhost:3000' "$API/habits")
expect "CORS preflight → 204" 204 "$code"

echo "▸ Регистрация и вход"
EMAIL="test_$(date +%s)_$RANDOM@example.com"
code=$(req POST /auth/register '{"first_name":"Т","email":"bad","password":"123"}')
expect "Невалидная регистрация → 422" 422 "$code"
code=$(req POST /auth/register "{\"first_name\":\"Тест\",\"last_name\":\"<b>Юзер</b>\",\"email\":\"$EMAIL\",\"password\":\"Secret123\",\"timezone\":\"Europe/Moscow\"}")
expect "Регистрация → 201" 201 "$code"
[ "$(body | jq -r '.data.user.last_name')" = "Юзер" ] && ok "HTML-теги вырезаны из имени (XSS)" || bad "Очистка HTML" "$(body)"
code=$(req GET /auth/me)
expect "GET /auth/me после регистрации → 200" 200 "$code"
code=$(req POST /auth/register "{\"first_name\":\"Тест\",\"email\":\"$EMAIL\",\"password\":\"Secret123\"}")
expect "Повторный email → 422" 422 "$code"

echo "▸ Привычки (CRUD)"
TODAY=$(TZ=Europe/Moscow date +%F)
code=$(req POST /habits '{"name":"","icon":"book","color":"red","habit_type":"x","frequency_type":"daily","start_date":"2026-13-01"}')
expect "Невалидная привычка → 422" 422 "$code"
code=$(req POST /habits "{\"name\":\"Вода\",\"icon\":\"glass-water\",\"color\":\"#3fa7a7\",\"habit_type\":\"quantity\",\"target_value\":2,\"unit\":\"л\",\"frequency_type\":\"daily\",\"start_date\":\"$TODAY\",\"reminder_time\":\"09:00\",\"category_id\":1}")
expect "Создание количественной привычки → 201" 201 "$code"
HID=$(body | jq -r '.data.habit.id')
code=$(req POST /habits "{\"name\":\"Зарядка\",\"icon\":\"sunrise\",\"color\":\"#e8834e\",\"habit_type\":\"check\",\"frequency_type\":\"weekdays\",\"weekdays\":[1,2,3,4,5,6,7],\"start_date\":\"$TODAY\"}")
expect "Создание привычки по дням недели → 201" 201 "$code"
CID=$(body | jq -r '.data.habit.id')
code=$(req GET "/habits/$HID")
expect "GET /habits/:id → 200" 200 "$code"
code=$(req PUT "/habits/$HID" "{\"name\":\"Вода 2 л\",\"icon\":\"glass-water\",\"color\":\"#3fa7a7\",\"habit_type\":\"quantity\",\"target_value\":2,\"unit\":\"л\",\"frequency_type\":\"daily\",\"start_date\":\"$TODAY\"}")
expect "PUT /habits/:id → 200" 200 "$code"
code=$(req GET /habits/1)
expect "Чужая привычка недоступна → 404" 404 "$code"

echo "▸ Отметки и геймификация"
code=$(req POST "/habits/$HID/logs" '{"value":0.5,"mode":"increment"}')
expect "Частичное выполнение → 200" 200 "$code"
[ "$(body | jq -r '.data.log.is_completed')" = "false" ] && ok "0.5 из 2 л — не выполнено" || bad "Частичное" "$(body)"
code=$(req POST "/habits/$HID/logs" '{"value":1.5,"mode":"increment"}')
[ "$(body | jq -r '.data.log.is_completed')" = "true" ] && ok "0.5 + 1.5 = 2 л — выполнено" || bad "Накопление" "$(body)"
XP1=$(body | jq -r '.data.rewards.level.xp')
code=$(req POST "/habits/$HID/logs" '{"value":2,"mode":"set"}')
XP2=$(body | jq -r '.data.rewards.level.xp')
[ "$XP1" = "$XP2" ] && ok "Повторная отметка не начисляет XP повторно ($XP1 = $XP2)" || bad "Идемпотентность XP" "$XP1 vs $XP2"
code=$(req POST "/habits/$CID/logs" '{}')
expect "Отметка простой привычки → 200" 200 "$code"
[ "$(body | jq -r '.data.rewards.perfect_day')" = "true" ] && ok "Идеальный день распознан" || bad "Идеальный день" "$(body | jq -c .data.rewards)"
code=$(req POST "/habits/$CID/logs" '{"date":"2099-01-01"}')
expect "Отметка в будущем → 422" 422 "$code"
code=$(req GET /achievements)
[ "$(body | jq '[.data.items[] | select(.unlocked)] | length')" -ge 2 ] && ok "Достижения «Первый шаг» и «Идеальный день» выданы" || bad "Достижения" "$(body | jq -c '[.data.items[] | {code, unlocked}]')"
code=$(req DELETE "/habits/$CID/logs/$TODAY")
expect "Снятие отметки → 200" 200 "$code"
[ "$(body | jq -r '.data.rewards.xp_delta')" -lt 0 ] && ok "XP за снятую отметку списан" || bad "Списание XP" "$(body | jq -c .data.rewards)"

echo "▸ Календарь и статистика"
for path in "/calendar" "/calendar/day" "/statistics/overview" "/statistics/daily" "/statistics/heatmap?weeks=26" \
            "/statistics/report?period=week" "/statistics/report?period=month" "/statistics/report?period=year&offset=-1"; do
  code=$(req GET "$path"); expect "GET $path" 200 "$code"
done
code=$(req GET "/calendar?from=2026-01-01&to=2026-12-31")
expect "Слишком длинный период календаря → 422" 422 "$code"

echo "▸ Архив, категории, шаблоны, уведомления, профиль"
code=$(req POST "/habits/$CID/archive"); expect "Архивация → 200" 200 "$code"
code=$(req POST "/habits/$CID/logs" '{}'); expect "Отметка архивной привычки → 409" 409 "$code"
code=$(req POST "/habits/$CID/restore"); expect "Восстановление → 200" 200 "$code"
code=$(req POST /categories '{"name":"Хобби","icon":"music","color":"#c06c9c"}'); expect "Своя категория → 201" 201 "$code"
CATID=$(body | jq -r '.data.id')
code=$(req PUT /categories/1 '{"name":"X","icon":"music","color":"#c06c9c"}'); expect "Системная категория защищена → 403" 403 "$code"
code=$(req DELETE "/categories/$CATID"); expect "Удаление своей категории → 200" 200 "$code"
code=$(req GET "/templates?search=%D1%87%D1%82%D0%B5%D0%BD"); expect "Поиск шаблонов → 200" 200 "$code"
code=$(req GET /notifications); expect "Уведомления → 200" 200 "$code"
code=$(req PUT /notifications/read-all); expect "Прочитать все → 200" 200 "$code"
code=$(req PUT /profile/settings '{"theme":"dark","timezone":"Asia/Almaty","notify_weekly_summary":false}'); expect "Настройки → 200" 200 "$code"
code=$(req PUT /profile/password '{"current_password":"wrong","new_password":"Another123"}'); expect "Неверный текущий пароль → 422" 422 "$code"
code=$(req PUT /profile/password '{"current_password":"Secret123","new_password":"Another123"}'); expect "Смена пароля → 200" 200 "$code"
code=$(req GET /admin/dashboard); expect "Пользователь не имеет доступа к админке → 403" 403 "$code"
code=$(req DELETE "/habits/$HID"); expect "Удаление привычки → 200" 200 "$code"

echo "▸ Ограничение попыток входа"
for i in 1 2 3 4 5; do req POST /auth/login "{\"email\":\"$EMAIL\",\"password\":\"Wrong000\"}" >/dev/null; done
code=$(req POST /auth/login "{\"email\":\"$EMAIL\",\"password\":\"Another123\"}")
expect "6-я попытка после 5 неудачных → 429" 429 "$code"

echo "▸ Администратор"
code=$(req POST /auth/login '{"email":"admin@habitflow.ru","password":"Admin12345"}' "$ADMIN_JAR"); expect "Вход администратора" 200 "$code"
for path in /admin/dashboard "/admin/analytics?days=90" "/admin/users?search=demo" /admin/categories /admin/templates /admin/achievements; do
  code=$(req GET "$path" "" "$ADMIN_JAR"); expect "GET $path" 200 "$code"
done
UID_=$(req GET "/admin/users?search=$EMAIL" "" "$ADMIN_JAR" >/dev/null; body | jq -r '.data[0].id')
code=$(req PUT "/admin/users/$UID_/status" '{"status":"blocked"}' "$ADMIN_JAR"); expect "Блокировка пользователя" 200 "$code"
code=$(req GET /auth/me); expect "Сессия заблокированного пользователя закрыта → 401/403" 401 "$([ "$code" = 403 ] && echo 401 || echo "$code")"
code=$(req PUT /admin/users/1/status '{"status":"blocked"}' "$ADMIN_JAR"); expect "Нельзя заблокировать себя → 403" 403 "$code"

rm -f "$JAR" "$ADMIN_JAR" /tmp/hf_body
echo
echo "Итого: $PASS пройдено, $FAIL с ошибками"
[ "$FAIL" -eq 0 ]
