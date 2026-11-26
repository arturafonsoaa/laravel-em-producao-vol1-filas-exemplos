# Copia para a app os arquivos do capítulo que não mudam entre as
# versões do job. Usado por reproduzir.sh e testar.sh.
mkdir -p app/app/Jobs app/app/Models app/app/Services
cp Models/*.php app/app/Models/
cp Services/*.php app/app/Services/
cp migrations/*.php app/database/migrations/
