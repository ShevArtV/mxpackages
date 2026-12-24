## 1. Прерванная установка
- [x] 1.1 Отметка, сбои, починка, повреждённый файл — tests/Modx/PendingInstallsTest.php, tests/Modx/InstallerTest.php, tests/Registry/LockInstallerTest.php
- [x] 1.2 Досрочное завершение процесса — tests/Support/UnfinishedTest.php
- [x] 1.3 Состояние `interrupted` — tests/Registry/StatusReportTest.php
- [x] 1.4 Время установки — tests/Modx/PackageTableTest.php
## 2. Защита админки
- [x] 2.1 Соседние разделы и пространство имён — tests/Guard/ManagerGuardTest.php
## 3. Реестр и зеркало
- [x] 3.1 `lock`: расхождение, прерванная установка, зеркало только для чтения — tests/Registry/LockBuilderTest.php
- [x] 3.2 Возврат зеркала после неудачи, согласие на другую сборку — tests/Registry/PackageAdderTest.php
- [x] 3.3 Сверка при записи, `withdraw` — tests/Mirror/WithdrawTest.php
## 4. Выпуск
- [x] 4.1 README, справка, changelog, версия
- [x] 4.2 openspec archive, релиз
