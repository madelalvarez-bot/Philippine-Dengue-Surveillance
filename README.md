# Philippine Dengue Surveillance Data Warehouse & Analytics

## Option 1: View Online (No Setup)
Open the **GitHub Pages** static preview in `docs/index.html` (works directly in any browser without XAMPP or MySQL).

---

## Option 2: Run the Live PHP + MySQL Dashboard Locally (XAMPP)

If your dashboard shows **`N/A`** or **`0`**, it means the `dengue_etl_dw` MySQL database hasn't been loaded on your PC yet. Follow these 3 steps:

1. **Start MySQL** in the **XAMPP Control Panel**.
2. **Load the Data Warehouse** (open PowerShell in this project folder and run):
   ```powershell
   .\run_etl.ps1
   ```
   *(This automatically creates `dengue_raw_dataset`, `dengue_etl_staging`, and `dengue_etl_dw`, and loads the CSVs from your current folder.)*
3. **Start the PHP Dashboard**:
   ```powershell
   C:\xampp\php\php.exe -S localhost:8000 -t dashboard
   ```
   Then open **http://localhost:8000** in your browser.
