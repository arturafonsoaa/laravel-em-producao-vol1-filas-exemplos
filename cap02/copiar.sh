# Copia para a app os arquivos do capítulo. Usado por reproduzir.sh e
# testar.sh.
mkdir -p app/app/Jobs app/app/Providers
cp Jobs/*.php app/app/Jobs/
cp Providers/*.php app/app/Providers/
cp config/database.php app/config/database.php
grep -q QueueRoutingServiceProvider app/bootstrap/providers.php ||
  sed -i 's/^];/    App\\Providers\\QueueRoutingServiceProvider::class,\n];/' \
    app/bootstrap/providers.php
