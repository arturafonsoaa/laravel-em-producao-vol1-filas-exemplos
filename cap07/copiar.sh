# Copia para a app os arquivos do capítulo que não mudam entre as
# versões. Usado por reproduzir.sh e testar.sh.
mkdir -p app/app/Jobs app/app/Models app/app/Services app/app/Actions
cp Models/*.php app/app/Models/
cp Services/*.php app/app/Services/
cp Jobs/SendInvoiceEmail.php Jobs/SendClosingReport.php \
  Jobs/LoadClosingInvoices.php app/app/Jobs/
cp Actions/InvoiceOrder.php app/app/Actions/
cp migrations/*.php app/database/migrations/
