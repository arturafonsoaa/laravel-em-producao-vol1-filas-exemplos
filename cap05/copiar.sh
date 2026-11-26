# Copia para a app os arquivos do capítulo que não mudam entre as
# versões do job. Usado por reproduzir.sh e testar.sh.
mkdir -p app/app/Jobs app/app/Models app/app/Services \
  app/app/Notifications
cp Models/*.php app/app/Models/
cp Services/*.php app/app/Services/
cp Notifications/*.php app/app/Notifications/
cp Providers/*.php app/app/Providers/
cp migrations/*.php app/database/migrations/
