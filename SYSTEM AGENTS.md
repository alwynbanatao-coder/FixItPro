SYSTEM AGENTS
👤 1. Service Seeker Agent (Customer)

Role:
Users who request home services (plumbing, electrical, etc.)

🔧 Responsibilities:
Register/Login
Enable location (Geofencing)
Search and select services
View recommended workers
Book services (date, time, address)
Send booking requests
Track worker arrival
Rate and review workers
🧠 DSS Integration:
Receives recommended workers based on:
Ratings ⭐
Distance 📍 (Geofencing)
Availability 📅
Service type 🔧
📍 Geofencing Role:
Detects user location
Shows nearby workers
Notifies when worker is near
📊 Activity History:
View:
Booking history
Frequently used services
🛠️ 2. Service Provider Agent (Worker)

Role:
Skilled workers offering services.

🔧 Responsibilities:
Register/Login
Manage profile & services
Set availability (online/offline)
Enable location tracking (Geofencing)
Receive booking requests
Accept/Decline jobs
Navigate to customer
Perform service
Mark job as completed
🧠 DSS Integration:
Receives insights:
“High demand area”
“Peak booking time”
📍 Geofencing Role:
Detects arrival at customer location
Auto-update status:
“Arrived”
“Completed”
💰 Earnings & Reports:
View:
Total jobs completed
Earnings 💰
Ratings trend ⭐
Performance stats
🧑‍💼 3. System Administrator Agent (Admin)

Role:
Controls and monitors the entire system.

🔧 Responsibilities:
Manage users and workers
Verify worker accounts
Monitor bookings (with location tracking)
Handle complaints
Manage service categories
🧠 DSS Integration:
Identify top-performing workers
Detect inactive/suspicious users
Support system decisions
📊 System Oversight:
Dashboard showing:
Total bookings 📊
Active users 👥
Popular services 🔥
System trends 📈
☁️ 4. SaaS Platform Agent (System Delivery)

Role:
Delivers the system as a web-based service.

⚙️ Functions:
User authentication
Data storage (cloud database)
System hosting
Real-time access عبر browser
💡 Key Features:
Web-based (mobile responsive)
No installation required
Accessible anytime, anywhere
🤖 5. Decision Support System (DSS Agent)

Role:
Core intelligence of the system.

⚙️ Functions:
Matches customers with best workers
Uses:
Ratings
Distance (Geofencing)
Availability
Service category
📤 Outputs:
Ranked worker recommendations
Smart suggestions
📍 6. Geofencing Agent (Location Intelligence)

Role:
Handles location-based triggers.

⚙️ Functions:
Detect user & worker location
Define service area (virtual boundary)
Trigger actions when:
Worker enters location → “Arrived”
Worker exits → “Completed”
📤 Outputs:
Real-time location updates
Proximity notifications
🔄 HOW ALL AGENTS WORK TOGETHER
User logs in (SaaS platform)
Geofencing detects location
DSS recommends nearby workers
User books service
Worker accepts and travels
Geofencing detects arrival
Service is completed
Data is stored
Customer reviews and rates service
Admin monitors and verifies operations

// FOR UI REFERENCES
https://www.taskrabbit.com/
https://www.angi.com/
https://www.mykuya.com/
