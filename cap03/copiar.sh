# Copia para a app os arquivos do capítulo que não mudam entre as
# versões do job. Usado por reproduzir.sh e testar.sh.
mkdir -p app/app/Jobs app/app/Models
cp Models/*.php app/app/Models/
cp migrations/*.php app/database/migrations/
cp config/services.php app/config/services.php
